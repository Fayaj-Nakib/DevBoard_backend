<?php

namespace App\Records\Import;

use App\Fields\FieldType;
use App\Fields\FieldValueException;
use App\Models\ActivityLog;
use App\Models\ImportBatch;
use App\Models\Record;
use App\Models\RecordType;
use App\Models\User;
use App\Records\Dedup;
use App\Records\RecordWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Preview and apply an import into one tracker.
 *
 * Each row becomes one of: create, update, unchanged, restore (an archived row with the same
 * external id comes back), duplicate (the same row appears earlier in the file) or invalid.
 * Matching uses the DevBoard row id (from our own export) first, then the external id, then the
 * tracker's duplicate rule (see matchKey). Every write goes
 * through RecordWriter, so values, titles, keys and history follow the same rules as the app.
 */
final class Importer
{
    public const ACTIONS = ['create', 'update', 'unchanged', 'restore', 'duplicate', 'invalid'];

    /** Rows returned in a preview (counts always cover the whole file). */
    public const PREVIEW_ROWS = 500;

    /** Row issues kept in a batch summary. */
    public const SUMMARY_ISSUES = 200;

    public function __construct(private RecordWriter $writer) {}

    /**
     * @param  array<string, ?string>  $mapping  validated by Mapper::validate
     * @param  array{blank_clears?: bool, date_order?: ?string}  $options
     * @return array{rows: list<array>, counts: array<string, int>, unknown_options: array, ambiguous_dates: list<string>}
     */
    public function plan(RecordType $type, ParsedFile $file, array $mapping, array $options = []): array
    {
        $type->loadMissing('fields');
        $fields = $type->liveFields();
        $parser = new ValueParser($options['date_order'] ?? null);
        $blankClears = (bool) ($options['blank_clears'] ?? false);

        // Every row of the tracker, archived included (an external id is unique across both).
        $existing = Record::where('record_type_id', $type->id)
            ->get(['id', 'title', 'values', 'external_id', 'archived_at', 'version', 'created_at']);
        $byExternal = $existing->whereNotNull('external_id')->keyBy('external_id');
        $byId = $existing->keyBy('id');
        $byKey = [];
        foreach ($existing->whereNull('archived_at')->sortBy('created_at') as $record) {
            $byKey[$this->matchKey($type, $fields, $record->values ?? [])] ??= $record;
        }

        $plan = [];
        $counts = array_fill_keys(self::ACTIONS, 0);
        $unknown = [];
        $ambiguous = [];
        $seenRecords = [];
        $seenKeys = [];
        $seenExternal = [];

        foreach ($file->rows as $row) {
            [$input, $external, $errors, $rowId] = $this->rowInput($row['cells'], $mapping, $fields, $parser, $blankClears, $unknown, $ambiguous);
            $entry = ['row' => $row['row'], 'external_id' => $external, 'input' => $input];

            if ($external !== null && isset($seenExternal[$external])) {
                $plan[] = $entry + ['action' => 'duplicate', 'title' => null, 'errors' => ['external_id' => "Same external id as row {$seenExternal[$external]}."]];
                $counts['duplicate']++;

                continue;
            }

            // A DevBoard id from another tracker (an export imported into a copy) matches nothing.
            $match = $rowId !== null ? $byId->get($rowId) : null;
            if ($match !== null && $external !== null && $match->external_id !== $external) {
                $owner = $byExternal->get($external);
                if ($match->external_id !== null || ($owner !== null && $owner->id !== $match->id)) {
                    $errors['external_id'] = 'This external id belongs to another row.';
                }
            }
            $match ??= $external !== null ? $byExternal->get($external) : null;
            $after = null;
            if ($errors === []) {
                try {
                    if ($match === null) {
                        $created = $this->writer->valuesFor($type, $input, null);
                        $key = $this->matchKey($type, $fields, $created);
                        $candidate = $byKey[$key] ?? null;
                        // A live row with the same key and no other external id is the same row.
                        if ($candidate !== null && ($candidate->external_id === null || $external === null)) {
                            $match = $candidate;
                        } else {
                            $after = $created;
                            if (isset($seenKeys[$key])) {
                                $plan[] = $entry + ['action' => 'duplicate', 'title' => $type->titleFor($created), 'errors' => ['_row' => "Same row as row {$seenKeys[$key]}."]];
                                $counts['duplicate']++;

                                continue;
                            }
                            $seenKeys[$key] = $row['row'];
                        }
                    }
                    if ($match !== null) {
                        $after = $this->writer->valuesFor($type, $input, $match->values ?? []);
                    }
                } catch (ValidationException $e) {
                    foreach ($e->errors() as $key => $messages) {
                        $errors[Str::after($key, 'values.')] = $messages[0];
                    }
                }
            }

            if ($errors !== []) {
                $plan[] = $entry + ['action' => 'invalid', 'title' => null, 'errors' => $errors];
                $counts['invalid']++;

                continue;
            }
            if ($external !== null) {
                $seenExternal[$external] = $row['row'];
            }

            if ($match === null) {
                $plan[] = $entry + ['action' => 'create', 'title' => $type->titleFor($after), 'values' => $after];
                $counts['create']++;

                continue;
            }
            if (isset($seenRecords[$match->id])) {
                $plan[] = $entry + ['action' => 'duplicate', 'title' => $match->title, 'record_id' => $match->id, 'errors' => ['_row' => "Same row as row {$seenRecords[$match->id]}."]];
                $counts['duplicate']++;

                continue;
            }
            $seenRecords[$match->id] = $row['row'];

            $changes = $this->writer->diff($match->values ?? [], $after);
            $setExternal = $external !== null && $match->external_id === null;
            if ($setExternal) {
                $changes['_external_id'] = ['from' => null, 'to' => $external];
            }
            $action = $match->archived_at !== null ? 'restore' : ($changes === [] ? 'unchanged' : 'update');
            $plan[] = $entry + [
                'action' => $action, 'title' => $type->titleFor($after), 'record_id' => $match->id,
                'version' => $match->version, 'changes' => $changes, 'set_external_id' => $setExternal,
            ];
            $counts[$action]++;
        }

        return [
            'rows' => $plan,
            'counts' => $counts,
            'unknown_options' => $this->unknownList($unknown, $fields),
            'ambiguous_dates' => array_keys($ambiguous),
        ];
    }

    /**
     * Apply a planned import in one transaction. Invalid rows block it unless $skipInvalid.
     *
     * @param  array<string, ?string>  $mapping
     */
    public function apply(RecordType $type, ParsedFile $file, string $fileName, array $mapping, array $options, User $user, bool $skipInvalid): ImportBatch
    {
        $plan = $this->plan($type, $file, $mapping, $options);
        if ($plan['counts']['invalid'] > 0 && ! $skipInvalid) {
            throw ValidationException::withMessages(['file' => $plan['counts']['invalid'].' rows are invalid. Fix them, change the mapping, or choose "skip invalid rows".']);
        }

        return DB::transaction(function () use ($type, $file, $fileName, $mapping, $plan, $user) {
            $batch = ImportBatch::create([
                'workspace_id' => $type->workspace_id,
                'record_type_id' => $type->id,
                'format' => $file->format,
                'file_name' => mb_substr($fileName, 0, 255),
                'file_hash' => $file->hash,
                'mapping' => (object) $mapping,
                'summary' => (object) [],
                'created_by' => $user->id,
            ]);
            $counts = ['created' => 0, 'updated' => 0, 'restored' => 0];
            $records = Record::whereIn('id', array_filter(array_column($plan['rows'], 'record_id')))->get()->keyBy('id');

            foreach ($plan['rows'] as $row) {
                switch ($row['action']) {
                    case 'create':
                        $this->writer->create($type, $row['input'], $user, $row['external_id'], 'import', $batch->id);
                        $counts['created']++;
                        break;
                    case 'restore':
                        $record = $this->writer->setArchived($records[$row['record_id']], false, $user, 'import');
                        $this->writer->update($record->refresh(), $type, $row['input'], $user, null,
                            $row['set_external_id'] ? ['external_id' => $row['external_id']] : [], 'import');
                        $counts['restored']++;
                        break;
                    case 'update':
                        $this->writer->update($records[$row['record_id']], $type, $row['input'], $user, $row['version'],
                            $row['set_external_id'] ? ['external_id' => $row['external_id']] : [], 'import');
                        $counts['updated']++;
                        break;
                }
            }

            $issues = array_slice(array_values(array_map(
                fn ($r) => ['row' => $r['row'], 'action' => $r['action'], 'errors' => $r['errors']],
                array_filter($plan['rows'], fn ($r) => isset($r['errors']))
            )), 0, self::SUMMARY_ISSUES);
            $batch->update([
                'created_count' => $counts['created'],
                'updated_count' => $counts['updated'],
                'restored_count' => $counts['restored'],
                'summary' => ['counts' => $plan['counts'], 'issues' => $issues],
            ]);
            $type->update(['import_mapping' => Mapper::learn($type, $mapping)]);

            // One activity entry for the whole import; values are never logged.
            ActivityLog::create([
                'workspace_id' => $type->workspace_id,
                'user_id' => $user->id,
                'subject_type' => 'import_batch',
                'subject_id' => $batch->id,
                'action' => 'records_imported',
                'payload' => ['record_type_id' => $type->id] + $counts,
                'created_at' => now(),
            ]);

            return $batch->refresh();
        });
    }

    /**
     * Archive the rows a batch created. Rows edited since the import (version > 1) are kept and
     * listed; rows already archived are left alone. Updates made by the import stay.
     *
     * @return array{archived: int, kept: list<array{id: string, title: string}>}
     */
    public function undo(ImportBatch $batch, User $user): array
    {
        if (! $batch->canUndo()) {
            throw ValidationException::withMessages(['batch' => $batch->undone_at !== null
                ? 'This import was already undone.'
                : 'This import can no longer be undone.']);
        }

        return DB::transaction(function () use ($batch, $user) {
            $rows = Record::where('import_batch_id', $batch->id)->whereNull('archived_at')->lockForUpdate()->get();
            $kept = [];
            $archived = 0;
            foreach ($rows as $record) {
                if ($record->version > 1) {
                    $kept[] = ['id' => $record->id, 'title' => $record->title];

                    continue;
                }
                $this->writer->setArchived($record, true, $user, 'import_undo');
                $archived++;
            }
            $batch->update(['undone_at' => now(), 'summary' => ($batch->summary ?? []) + ['undo' => ['archived' => $archived, 'kept' => count($kept)]]]);

            return ['archived' => $archived, 'kept' => $kept];
        });
    }

    /**
     * Which existing row a new one is. The tracker's duplicate rule with blanks counted as
     * values ("Acme / Analyst / no link" is the row "Acme / Analyst / no link"), so a sheet
     * without links still re-imports onto its own rows. Without a rule, or with none of its
     * fields filled, only identical values match: two different rows are never merged.
     */
    private function matchKey(RecordType $type, $fields, array $values): string
    {
        $parts = [];
        $filled = false;
        foreach ($type->dedup_fields ?? [] as $key) {
            $field = $fields[$key] ?? null;
            $value = $values[$key] ?? null;
            if ($field !== null && $value !== null) {
                $filled = true;
                $parts[] = $key.'='.Dedup::normalise($field->fieldType(), $value);
            } else {
                $parts[] = $key.'=';
            }
        }
        if ($filled) {
            return 'k:'.hash('sha256', implode("\x1F", $parts));
        }

        return 'v:'.hash('sha256', json_encode(self::canonical($values)));
    }

    private static function canonical(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        $v = array_map(self::canonical(...), $v);
        if (! array_is_list($v)) {
            ksort($v);
        }

        return $v;
    }

    /* ── one row ───────────────────────────────────────────────────────── */

    /**
     * @return array{0: array<string, mixed>, 1: ?string, 2: array<string, string>, 3: ?string} input, external id, errors, DevBoard row id
     */
    private function rowInput(array $cells, array $mapping, $fields, ValueParser $parser, bool $blankClears, array &$unknown, array &$ambiguous): array
    {
        $direct = [];
        $parts = [];
        $external = null;
        $rowId = null;
        $errors = [];
        foreach ($mapping as $column => $target) {
            if ($target === null || ! array_key_exists($column, $cells)) {
                continue;
            }
            $cell = $cells[$column];
            if ($target === Mapper::EXTERNAL_ID) {
                $external = $this->externalId($cell, $errors);
            } elseif ($target === Mapper::ROW_ID) {
                $rowId = is_string($cell) && Str::isUuid(trim($cell)) ? strtolower(trim($cell)) : null;
            } elseif (str_contains($target, '.')) {
                [$key, $part] = explode('.', $target, 2);
                $parts[$key][$part] = is_string($cell) ? ValueParser::unguard(trim($cell)) : $cell;
            } else {
                $direct[$target] = $cell;
            }
        }

        $input = [];
        foreach ($fields as $key => $field) {
            if (! array_key_exists($key, $direct) && ! isset($parts[$key])) {
                continue;
            }
            $type = $field->fieldType();
            $config = $field->config ?? [];
            try {
                $value = $parser->parse($type, $direct[$key] ?? null, $config);
                $value = $this->withParts($type, $value, $parts[$key] ?? [], $config);
            } catch (UnknownOptionException $e) {
                foreach ($e->labels as $label) {
                    $unknown[$key][$label] = ($unknown[$key][$label] ?? 0) + 1;
                }
                $errors[$key] = $e->getMessage();

                continue;
            } catch (AmbiguousDateException $e) {
                $ambiguous[$key] = true;
                $errors[$key] = $e->getMessage();

                continue;
            } catch (FieldValueException $e) {
                $errors[$key] = $e->getMessage();

                continue;
            }
            if ($value !== null || $blankClears) {
                $input[$key] = $value;
            }
        }

        return [$input, $external, $errors, $rowId];
    }

    /** Separate currency / min / max columns of a money field. */
    private function withParts(FieldType $type, mixed $value, array $parts, array $config): mixed
    {
        $currency = null;
        if (isset($parts['currency']) && is_string($parts['currency']) && trim($parts['currency']) !== '') {
            // "€", "Tk", "eur" or "EUR"; anything else goes through as-is and normalise rejects it.
            $currency = ValueParser::splitCurrency($parts['currency'])[1] ?? strtoupper(trim($parts['currency']));
        }
        if ($type === FieldType::Money) {
            if (is_array($value) && $currency !== null) {
                $value['currency'] = $currency;
            }

            return $value;
        }
        if ($type !== FieldType::MoneyRange) {
            return $value;
        }
        $hasMin = isset($parts['min']) && $parts['min'] !== '';
        $hasMax = isset($parts['max']) && $parts['max'] !== '';
        $period = null;
        if (isset($parts['period']) && is_string($parts['period']) && trim($parts['period']) !== '') {
            $period = match (strtolower(trim($parts['period']))) {
                'year', 'yearly', 'annual', 'annually', 'yr', 'y' => 'year',
                'month', 'monthly', 'mo', 'm' => 'month',
                'hour', 'hourly', 'hr', 'h' => 'hour',
                default => throw new FieldValueException("\"{$parts['period']}\" is not a period. Use year, month or hour."),
            };
        }
        if ($value === null && ($hasMin || $hasMax)) {
            $amount = function (string $s) {
                $a = ValueParser::amount(preg_replace('/[^\d.,kKmM\s]/u', '', $s));

                return $a ?? throw new FieldValueException("\"{$s}\" is not an amount.");
            };
            $value = array_filter([
                'min' => $hasMin ? $amount((string) $parts['min']) : null,
                'max' => $hasMax ? $amount((string) $parts['max']) : null,
                'period' => $config['period'] ?? 'year',
            ], fn ($v) => $v !== null);
        }
        if (is_array($value) && $currency !== null) {
            $value['currency'] = $currency;
        }
        if (is_array($value) && $period !== null) {
            $value['period'] = $period;
        }

        return $value;
    }

    private function externalId(mixed $cell, array &$errors): ?string
    {
        if ($cell === null || is_array($cell) || is_bool($cell)) {
            return null;
        }
        $id = trim((string) $cell);
        if ($id === '') {
            return null;
        }
        if (mb_strlen($id) > 120) {
            $errors['external_id'] = 'The external id is longer than 120 characters.';

            return null;
        }

        return $id;
    }

    /** @return list<array{field: string, label: string, values: list<array{label: string, count: int}>}> */
    private function unknownList(array $unknown, $fields): array
    {
        $out = [];
        foreach ($unknown as $key => $labels) {
            arsort($labels);
            $out[] = [
                'field' => $key,
                'label' => $fields[$key]->label,
                'values' => array_map(fn ($l, $c) => ['label' => (string) $l, 'count' => $c], array_keys($labels), $labels),
            ];
        }

        return $out;
    }
}
