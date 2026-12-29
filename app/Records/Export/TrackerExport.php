<?php

namespace App\Records\Export;

use App\Fields\FieldType;
use App\Models\Record;
use App\Models\RecordField;
use App\Models\RecordType;
use App\Support\CsvGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * One tracker's rows as CSV (for spreadsheets) or JSON (for DevBoard and scripts).
 *
 * CSV: UTF-8 with a BOM, field labels as headers, option labels, ISO dates, Yes/No, money as
 * an amount column plus a currency column, the external id, the row's DevBoard id (so a
 * re-import updates exactly that row), and every cell through CsvGuard.
 * The import maps these headers back automatically, so export → import is lossless.
 *
 * JSON: {format: "devboard-tracker", version: 1, tracker: {name, template_key, fields},
 * records: [{id, external_id, title, archived, values}]}, with values exactly as stored (keys and
 * option ids), which the import also reads.
 */
final class TrackerExport
{
    public const FORMAT = 'devboard-tracker';

    public const VERSION = 1;

    /** @param  Collection<int, RecordField>  $fields  in column order */
    public function __construct(private RecordType $type, private Collection $fields, private bool $withArchived) {}

    public function headers(): array
    {
        $out = [];
        foreach ($this->fields as $f) {
            $out[] = match ($f->fieldType()) {
                FieldType::Money => [$f->label, "{$f->label} currency"],
                FieldType::MoneyRange => ["{$f->label} min", "{$f->label} max", "{$f->label} currency", "{$f->label} period"],
                default => [$f->label],
            };
        }
        $out = array_merge(...$out ?: [[]]);
        $out[] = 'External ID';
        if ($this->withArchived) {
            $out[] = 'Archived';
        }
        $out[] = 'DevBoard ID';

        return $out;
    }

    public function csvRow(Record $record): array
    {
        $values = $record->values ?? [];
        $cells = [];
        foreach ($this->fields as $f) {
            $v = $values[$f->key] ?? null;
            $config = $f->config ?? [];
            $labels = array_column($config['options'] ?? [], 'label', 'id');
            switch ($f->fieldType()) {
                case FieldType::Money:
                    array_push($cells, $v['amount'] ?? null, $v['currency'] ?? null);
                    break;
                case FieldType::MoneyRange:
                    array_push($cells, $v['min'] ?? null, $v['max'] ?? null, $v['currency'] ?? null, $v['period'] ?? null);
                    break;
                case FieldType::Select:
                    $cells[] = $v === null ? null : ($labels[$v] ?? $v);
                    break;
                case FieldType::MultiSelect:
                    $cells[] = $v === null ? null : implode('; ', array_map(fn ($id) => $labels[$id] ?? $id, $v));
                    break;
                case FieldType::Checkbox:
                    $cells[] = $v === null ? null : ($v ? 'Yes' : 'No');
                    break;
                default:
                    $cells[] = $v;
            }
        }
        $cells[] = $record->external_id;
        if ($this->withArchived) {
            $cells[] = $record->archived_at !== null ? 'Yes' : 'No';
        }
        $cells[] = $record->id;

        return CsvGuard::row($cells);
    }

    /** Writes the whole CSV to $out. */
    public function writeCsv($out, Builder $records): void
    {
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, CsvGuard::row($this->headers()), ',', '"', '');
        foreach ($records->cursor() as $record) {
            fputcsv($out, $this->csvRow($record), ',', '"', '');
        }
    }

    public function trackerMeta(): array
    {
        return [
            'name' => $this->type->name,
            'template_key' => $this->type->template_key,
            'fields' => $this->fields->map(fn (RecordField $f) => [
                'key' => $f->key, 'label' => $f->label, 'type' => $f->type, 'config' => (object) ($f->config ?? []), 'required' => $f->required,
            ])->values()->all(),
        ];
    }

    /** Writes the whole JSON document to $out, one record at a time. */
    public function writeJson($out, Builder $records): void
    {
        $keys = array_flip($this->fields->pluck('key')->all());
        fwrite($out, '{"format":"'.self::FORMAT.'","version":'.self::VERSION.',"exported_at":'.json_encode(now()->toIso8601String())
            .',"tracker":'.json_encode($this->trackerMeta(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).',"records":[');
        $first = true;
        foreach ($records->cursor() as $record) {
            fwrite($out, ($first ? '' : ',').json_encode([
                'id' => $record->id,
                'external_id' => $record->external_id,
                'title' => $record->title,
                'archived' => $record->archived_at !== null,
                'values' => (object) array_intersect_key($record->values ?? [], $keys),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $first = false;
        }
        fwrite($out, ']}');
    }
}
