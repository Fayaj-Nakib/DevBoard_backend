<?php

namespace App\Records;

use App\Fields\FieldValueException;
use App\Models\Record;
use App\Models\RecordChange;
use App\Models\RecordType;
use App\Models\User;
use App\Records\Templates\Templates;
use App\Support\LocalDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Every write to a record goes through here: values are validated and normalised by their
 * field type, the title and duplicate key are derived, and each change is kept in
 * record_changes as {field: {from, to}}.
 */
class RecordWriter
{
    public function create(RecordType $type, array $input, User $user, ?string $externalId = null, string $source = 'web', ?string $importBatchId = null): Record
    {
        $values = $this->derive($type, [], $this->normalise($type, $input, [], creating: true));
        $this->assertExternalIdFree($type, $externalId);

        return DB::transaction(function () use ($type, $values, $user, $externalId, $source, $importBatchId) {
            $record = Record::create([
                'workspace_id' => $type->workspace_id,
                'record_type_id' => $type->id,
                'title' => $this->title($type, $values),
                'values' => (object) $values,
                'external_id' => $externalId,
                'dedup_key' => Dedup::key($type, $values),
                'import_batch_id' => $importBatchId,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $this->log($record, $user, 'created', $source, $this->diff([], $values));

            // Reload so columns filled by database defaults (version, archived_at) are present:
            // clients send version back as expected_version on their next edit.
            return $record->refresh();
        });
    }

    /**
     * Merge a partial update: keys present in $input are set (null clears them); others are
     * kept. $expectedVersion guards against overwriting an edit made in another tab.
     *
     * @param  array{external_id?: ?string}  $meta
     */
    public function update(Record $record, RecordType $type, array $input, User $user, ?int $expectedVersion = null, array $meta = [], string $source = 'web'): Record
    {
        if ($expectedVersion !== null && $expectedVersion !== $record->version) {
            throw new ConflictHttpException('This record was changed by someone else. Reload it and try again.');
        }

        $before = $record->values ?? [];
        $after = $this->derive($type, $before, $this->normalise($type, $input, $before, creating: false));
        $changes = $this->diff($before, $after);

        $externalIdChanged = array_key_exists('external_id', $meta) && $meta['external_id'] !== $record->external_id;
        if ($externalIdChanged) {
            $this->assertExternalIdFree($type, $meta['external_id'], $record->id);
            $changes['_external_id'] = ['from' => $record->external_id, 'to' => $meta['external_id']];
        }
        if ($changes === []) {
            return $record;
        }

        return DB::transaction(function () use ($record, $type, $after, $changes, $user, $meta, $externalIdChanged, $source) {
            // The version check is repeated in the UPDATE itself, so two simultaneous saves
            // cannot both win.
            $updated = Record::whereKey($record->id)->where('version', $record->version)->update([
                'title' => $this->title($type, $after),
                'values' => json_encode((object) $after),
                'dedup_key' => Dedup::key($type, $after),
                'external_id' => $externalIdChanged ? $meta['external_id'] : $record->external_id,
                'updated_by' => $user->id,
                'version' => $record->version + 1,
                'updated_at' => now(),
            ]);
            if ($updated !== 1) {
                throw new ConflictHttpException('This record was changed by someone else. Reload it and try again.');
            }
            $this->log($record, $user, 'updated', $source, $changes);

            return $record->refresh();
        });
    }

    public function setArchived(Record $record, bool $archived, User $user, string $source = 'web'): Record
    {
        if (($record->archived_at !== null) === $archived) {
            return $record;
        }

        return DB::transaction(function () use ($record, $archived, $user, $source) {
            $record->forceFill([
                'archived_at' => $archived ? now() : null,
                'updated_by' => $user->id,
                'version' => $record->version + 1,
            ])->save();
            $this->log($record, $user, $archived ? 'archived' : 'restored', $source, []);

            return $record;
        });
    }

    /**
     * Validate $input against the tracker's live fields and merge it into $current.
     *
     * @return array<string, mixed> the complete normalised values
     */
    public function normalise(RecordType $type, array $input, array $current, bool $creating): array
    {
        $fields = $type->liveFields();
        $archived = $type->fields->whereNotNull('archived_at')->keyBy('key');
        $errors = [];
        $values = $current;

        foreach ($input as $key => $raw) {
            $key = (string) $key;
            $field = $fields[$key] ?? null;
            if ($field === null) {
                $errors["values.{$key}"] = isset($archived[$key]) ? 'This field is archived.' : 'This field does not exist.';

                continue;
            }
            try {
                $value = $field->fieldType()->normalise($raw, $field->config ?? []);
            } catch (FieldValueException $e) {
                $errors["values.{$key}"] = $e->getMessage();

                continue;
            }
            if ($value === null) {
                unset($values[$key]);
            } else {
                $values[$key] = $value;
            }
        }

        foreach ($fields as $key => $field) {
            $isRequired = $field->required || $key === $type->title_field_key;
            $touched = $creating || array_key_exists($key, $input);
            if ($isRequired && $touched && ! isset($values[$key]) && ! isset($errors["values.{$key}"])) {
                $errors["values.{$key}"] = "{$field->label} is required.";
            }
        }

        if ($errors === [] && strlen((string) json_encode((object) $values)) > Record::MAX_VALUES_BYTES) {
            $errors['values'] = 'This record is too large (the limit is 64 KB).';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $values;
    }

    /**
     * The values a create (no $current) or an update would store, without writing anything:
     * used by the import preview. Throws ValidationException like create/update.
     */
    public function valuesFor(RecordType $type, array $input, ?array $current): array
    {
        return $this->derive($type, $current ?? [], $this->normalise($type, $input, $current ?? [], creating: $current === null));
    }

    /** Values a template fills in by itself (e.g. Applied on, when Stage first becomes Applied). */
    private function derive(RecordType $type, array $before, array $after): array
    {
        $template = Templates::find($type->template_key);

        return $template === null ? $after : $template->derive($type, $before, $after, LocalDate::todayString());
    }

    /** The row title, used for search, links and lists. */
    public function title(RecordType $type, array $values): string
    {
        return $type->titleFor($values);
    }

    /** @return array<string, array{from: mixed, to: mixed}> */
    public function diff(array $before, array $after): array
    {
        $changes = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            $from = $before[$key] ?? null;
            $to = $after[$key] ?? null;
            if (self::canonical($from) !== self::canonical($to)) {
                $changes[$key] = ['from' => $from, 'to' => $to];
            }
        }

        return $changes;
    }

    /**
     * Postgres jsonb stores object keys in its own order, so {min, max} read back as {max, min}.
     * Objects compare by key, lists by position (multi-select ids are kept in option order).
     */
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

    public function log(Record $record, ?User $user, string $action, string $source, array $changes): void
    {
        RecordChange::create([
            'record_id' => $record->id,
            'workspace_id' => $record->workspace_id,
            'user_id' => $user?->id,
            'action' => $action,
            'source' => $source,
            'changes' => (object) $changes,
            'created_at' => now(),
        ]);
    }

    private function assertExternalIdFree(RecordType $type, ?string $externalId, ?string $exceptId = null): void
    {
        if ($externalId === null) {
            return;
        }
        $taken = Record::where('record_type_id', $type->id)->where('external_id', $externalId)
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['external_id' => 'Another record in this tracker already has this external id.']);
        }
    }
}
