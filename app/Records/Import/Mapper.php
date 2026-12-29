<?php

namespace App\Records\Import;

use App\Fields\FieldType;
use App\Models\RecordType;
use App\Records\Dedup;

/**
 * Column → field mapping. Targets are a field key, a part of a money field ("salary.currency",
 * "salary.min", "salary.max"), "external_id", or null (ignore the column).
 *
 * Automatic matching, in order: the field key, the field label, then what this tracker learnt
 * from earlier imports. Matching ignores case, spaces, accents and punctuation, so
 * "Application Deadline" finds a field labelled "Application deadline" or keyed application_deadline.
 */
final class Mapper
{
    public const EXTERNAL_ID = 'external_id';

    /** The row's own id, from a DevBoard export: matches that exact row on re-import. */
    public const ROW_ID = 'devboard_id';

    /** Headers that mean "the row's id in my spreadsheet". */
    private const EXTERNAL_ALIASES = ['externalid', 'external', 'sourceid', 'rowid'];

    public static function fold(string $s): string
    {
        return str_replace(' ', '', Dedup::text($s));
    }

    /**
     * Every target the tracker offers, with a label for the UI.
     *
     * @return array<string, string> target => label
     */
    public static function targets(RecordType $type): array
    {
        $out = [];
        foreach ($type->liveFields() as $f) {
            $out[$f->key] = $f->label;
            if ($f->type === FieldType::Money->value) {
                $out["{$f->key}.currency"] = "{$f->label}: currency";
            }
            if ($f->type === FieldType::MoneyRange->value) {
                $out["{$f->key}.min"] = "{$f->label}: minimum";
                $out["{$f->key}.max"] = "{$f->label}: maximum";
                $out["{$f->key}.currency"] = "{$f->label}: currency";
                $out["{$f->key}.period"] = "{$f->label}: period";
            }
        }
        $out[self::EXTERNAL_ID] = 'External ID (row id from your spreadsheet)';
        $out[self::ROW_ID] = 'DevBoard ID (from a DevBoard export)';

        return $out;
    }

    /**
     * The automatic mapping for these columns. Each target is used once (the first column wins).
     *
     * @param  list<string>  $columns
     * @return array<string, ?string>
     */
    public static function auto(RecordType $type, array $columns): array
    {
        $targets = self::targets($type);
        $byFolded = [];
        // Lowest priority first, so stronger matches overwrite: learnt aliases, labels, keys.
        foreach ($type->import_mapping ?? [] as $folded => $target) {
            if ($target === null || isset($targets[$target])) {
                $byFolded[$folded] = $target;
            }
        }
        foreach ($targets as $target => $label) {
            if ($target !== self::EXTERNAL_ID && $target !== self::ROW_ID) {
                $byFolded[self::fold(str_replace(':', '', $label))] = $target;
                $byFolded[self::fold(str_replace(': minimum', ' min', str_replace(': maximum', ' max', $label)))] = $target;
            }
        }
        foreach (self::EXTERNAL_ALIASES as $alias) {
            $byFolded[$alias] = self::EXTERNAL_ID;
        }
        foreach (array_keys($targets) as $target) {
            $byFolded[self::fold(str_replace(['_', '.'], ' ', $target))] = $target;
        }

        $used = [];
        $mapping = [];
        foreach ($columns as $column) {
            $target = $byFolded[self::fold($column)] ?? null;
            if ($target !== null && isset($used[$target])) {
                $target = null;
            }
            if ($target !== null) {
                $used[$target] = true;
            }
            $mapping[$column] = $target;
        }

        return $mapping;
    }

    /**
     * Check a mapping sent by the client: every column known, every target real, none twice.
     *
     * @param  array<string, mixed>  $given
     * @param  list<string>  $columns
     * @return array<string, ?string>
     */
    public static function validate(RecordType $type, array $given, array $columns): array
    {
        $targets = self::targets($type);
        $mapping = self::auto($type, $columns);
        $errors = [];
        foreach ($given as $column => $target) {
            $column = (string) $column;
            if (! in_array($column, $columns, true)) {
                $errors[] = "There is no column \"{$column}\" in the file.";

                continue;
            }
            if ($target !== null && (! is_string($target) || ! isset($targets[$target]))) {
                $errors[] = "\"{$column}\" is mapped to a field this tracker doesn't have.";

                continue;
            }
            $mapping[$column] = $target;
        }
        $seen = [];
        foreach ($mapping as $column => $target) {
            if ($target === null) {
                continue;
            }
            if (isset($seen[$target])) {
                $errors[] = "\"{$seen[$target]}\" and \"{$column}\" are both mapped to {$targets[$target]}.";
            }
            $seen[$target] = $column;
        }
        if ($errors !== []) {
            throw new ImportFileException(implode(' ', $errors));
        }

        return $mapping;
    }

    /** What this tracker should remember for next time: {folded header: target}. */
    public static function learn(RecordType $type, array $mapping): array
    {
        $learnt = $type->import_mapping ?? [];
        foreach ($mapping as $column => $target) {
            $folded = self::fold((string) $column);
            if ($target === null) {
                unset($learnt[$folded]);
            } else {
                $learnt[$folded] = $target;
            }
        }

        return array_slice($learnt, -300, null, true);
    }
}
