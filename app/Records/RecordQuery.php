<?php

namespace App\Records;

use App\Fields\FieldType;
use App\Fields\FieldValueException;
use App\Models\Record;
use App\Models\RecordField;
use App\Models\RecordType;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Server-side search, filtering, sorting and pagination of a tracker's records.
 *
 * A query spec (the same shape the API, the table URL and saved views use):
 *   {q, filters: {match: all|any, rules: [{field, op, value}]}, sort: [{field, dir}],
 *    archived: exclude|only|include, page, per_page, fields: [keys]}
 *
 * Every field key and operator is checked against the tracker's live fields first. Keys and
 * values reach SQL only as bound parameters. Stored values are normalised on write, and the
 * casts below are additionally guarded, so a filter can never raise a database error.
 */
class RecordQuery
{
    public const MAX_RULES = 20;

    public const MAX_SORT = 3;

    public const DEFAULT_PER_PAGE = 50;

    public const MAX_PER_PAGE = 200;

    /** System columns, available on every tracker. */
    private const SYSTEM = ['_title' => 'text', '_created_at' => 'date', '_updated_at' => 'date'];

    private const SYSTEM_DATE_OPS = ['on', 'before', 'after', 'between'];

    /** @var Collection<string, RecordField> */
    private Collection $fields;

    public function __construct(private RecordType $type, private CarbonImmutable $today)
    {
        $this->fields = $type->liveFields();
    }

    /* ── Spec validation ───────────────────────────────────────────────── */

    /**
     * Read a spec from request input (filters may arrive as a JSON string, sort as
     * "key:dir,key:dir", fields as "a,b") and validate it.
     */
    public function specFromInput(array $input): array
    {
        $filters = $input['filters'] ?? null;
        if (is_string($filters)) {
            $filters = json_decode($filters, true);
            if (! is_array($filters)) {
                throw ValidationException::withMessages(['filters' => 'Filters must be valid JSON.']);
            }
        }
        $sort = $input['sort'] ?? null;
        if (is_string($sort)) {
            $sort = array_values(array_filter(array_map(function ($part) {
                [$field, $dir] = array_pad(explode(':', trim($part), 2), 2, 'asc');

                return $field === '' ? null : ['field' => $field, 'dir' => $dir];
            }, explode(',', $sort))));
        }
        $fields = $input['fields'] ?? null;
        if (is_string($fields)) {
            $fields = array_values(array_filter(array_map('trim', explode(',', $fields))));
        }

        return $this->validate([
            'q' => $input['q'] ?? null,
            'filters' => $filters,
            'sort' => $sort,
            'archived' => $input['archived'] ?? 'exclude',
            'page' => $input['page'] ?? 1,
            'per_page' => $input['per_page'] ?? self::DEFAULT_PER_PAGE,
            'fields' => $fields,
        ]);
    }

    public function validate(array $spec): array
    {
        $errors = [];

        $q = $spec['q'] ?? null;
        if ($q !== null && (! is_string($q) || mb_strlen($q) > 200)) {
            $errors['q'] = 'Search text must be at most 200 characters.';
        }
        $q = is_string($q) && trim($q) !== '' ? trim($q) : null;

        $filters = $spec['filters'] ?? null;
        $match = 'all';
        $rules = [];
        if ($filters !== null) {
            if (! is_array($filters)) {
                $errors['filters'] = 'Filters must be an object with match and rules.';
            } else {
                $match = $filters['match'] ?? 'all';
                if (! in_array($match, ['all', 'any'], true)) {
                    $errors['filters.match'] = 'Match must be all or any.';
                }
                $rawRules = $filters['rules'] ?? [];
                if (! is_array($rawRules) || ! array_is_list($rawRules) || count($rawRules) > self::MAX_RULES) {
                    $errors['filters.rules'] = 'Use a list of at most '.self::MAX_RULES.' rules.';
                    $rawRules = [];
                }
                foreach ($rawRules as $i => $rule) {
                    try {
                        $rules[] = $this->validateRule(is_array($rule) ? $rule : []);
                    } catch (FieldValueException $e) {
                        $errors["filters.rules.{$i}"] = $e->getMessage();
                    }
                }
            }
        }

        $sort = [];
        $rawSort = $spec['sort'] ?? [];
        if (! is_array($rawSort) || ! array_is_list($rawSort) || count($rawSort) > self::MAX_SORT) {
            $errors['sort'] = 'Sort by at most '.self::MAX_SORT.' columns.';
            $rawSort = [];
        }
        foreach ($rawSort as $i => $s) {
            $field = is_array($s) ? ($s['field'] ?? null) : null;
            $dir = is_array($s) ? strtolower((string) ($s['dir'] ?? 'asc')) : 'asc';
            if (! in_array($dir, ['asc', 'desc'], true)) {
                $errors["sort.{$i}"] = 'Sort direction must be asc or desc.';
            } elseif (! is_string($field) || ! ($this->isSystem($field) || ($this->fields[$field] ?? null)?->fieldType()->sortable())) {
                $errors["sort.{$i}"] = 'This column cannot be sorted.';
            } else {
                $sort[] = ['field' => $field, 'dir' => $dir];
            }
        }

        $archived = $spec['archived'] ?? 'exclude';
        if (! in_array($archived, ['exclude', 'only', 'include'], true)) {
            $errors['archived'] = 'Archived must be exclude, only or include.';
        }
        $page = filter_var($spec['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        $perPage = filter_var($spec['per_page'] ?? self::DEFAULT_PER_PAGE, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_PER_PAGE]]);
        if ($page === false) {
            $errors['page'] = 'Page must be a positive number.';
        }
        if ($perPage === false) {
            $errors['per_page'] = 'Per page must be between 1 and '.self::MAX_PER_PAGE.'.';
        }

        $fields = $spec['fields'] ?? null;
        if ($fields !== null && (! is_array($fields) || array_diff($fields, $this->fields->keys()->all()) !== [])) {
            $errors['fields'] = 'Fields must be keys of this tracker.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'q' => $q,
            'filters' => ['match' => $match, 'rules' => $rules],
            'sort' => $sort,
            'archived' => $archived,
            'page' => $page,
            'per_page' => $perPage,
            'fields' => $fields,
        ];
    }

    private function isSystem(string $field): bool
    {
        return isset(self::SYSTEM[$field]);
    }

    /** @return array{field: string, op: string, value: mixed} */
    private function validateRule(array $rule): array
    {
        $key = $rule['field'] ?? null;
        $op = $rule['op'] ?? null;
        $value = $rule['value'] ?? null;
        if (! is_string($key) || ! is_string($op)) {
            throw new FieldValueException('Each rule needs a field and an operator.');
        }

        if ($this->isSystem($key)) {
            $ops = $key === '_title' ? ['contains', 'not_contains', 'equals'] : self::SYSTEM_DATE_OPS;
            if (! in_array($op, $ops, true)) {
                throw new FieldValueException("The operator {$op} does not apply to {$key}.");
            }
            $type = $key === '_title' ? FieldType::Text : FieldType::Date;
            $config = [];
        } else {
            $field = $this->fields[$key] ?? null;
            if ($field === null) {
                throw new FieldValueException("The field {$key} does not exist.");
            }
            $type = $field->fieldType();
            $config = $field->config ?? [];
            if (! in_array($op, $type->operators(), true)) {
                throw new FieldValueException("The operator {$op} does not apply to {$field->label}.");
            }
        }

        if ($op === 'not_superset_of_field') {
            return ['field' => $key, 'op' => $op, 'value' => $this->otherMultiSelect($key, $value)];
        }

        return ['field' => $key, 'op' => $op, 'value' => $this->validateOperand($type, $op, $value, $config)];
    }

    /**
     * not_superset_of_field: "this field does not contain every option of that one", e.g.
     * Documents ready vs Documents required. The other field must be a multi select whose
     * options all exist in this field (same option ids), or the comparison would mean nothing.
     */
    private function otherMultiSelect(string $key, mixed $other): string
    {
        $field = $this->fields[$key];
        $target = is_string($other) ? ($this->fields[$other] ?? null) : null;
        if ($target === null || $other === $key || $target->fieldType() !== FieldType::MultiSelect) {
            throw new FieldValueException('Compare with another multi-select field of this tracker.');
        }
        $mine = array_column($field->config['options'] ?? [], 'id');
        if (array_diff(array_column($target->config['options'] ?? [], 'id'), $mine) !== []) {
            throw new FieldValueException("{$field->label} and {$target->label} must have the same options to be compared.");
        }

        return $other;
    }

    private function validateOperand(FieldType $type, string $op, mixed $value, array $config): mixed
    {
        $ids = array_column($config['options'] ?? [], 'id');
        $list = function (mixed $v, int $max = 50) use ($ids): array {
            if (! is_array($v) || ! array_is_list($v) || $v === [] || count($v) > $max || array_diff($v, $ids) !== []) {
                throw new FieldValueException('Choose one or more options of this field.');
            }

            return array_values(array_unique($v));
        };
        $pair = function (mixed $v, callable $each): array {
            if (! is_array($v) || count($v) !== 2 || ! array_is_list($v)) {
                throw new FieldValueException('Give two values: from and to.');
            }

            return [$each($v[0]), $each($v[1])];
        };
        $number = fn ($v) => is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) ? (float) $v
            : throw new FieldValueException('Enter a number.');

        return match ($op) {
            'is_empty', 'not_empty', 'is_true', 'is_false', 'past_due' => null,
            'contains', 'not_contains', 'equals' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 200
                ? mb_strtolower(trim($value)) : throw new FieldValueException('Enter some text (at most 200 characters).'),
            'is', 'is_not' => is_string($value) && in_array($value, $ids, true) ? $value : throw new FieldValueException('Choose an option of this field.'),
            'is_any_of', 'is_none_of', 'has_any', 'has_all', 'has_none' => $list($value),
            'currency_is' => is_string($value) && preg_match('/^[A-Za-z]{3}$/', $value) ? strtoupper($value) : throw new FieldValueException('Use a 3-letter currency code.'),
            'within_next_days', 'within_last_days' => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]) !== false
                ? (int) $value : throw new FieldValueException('Enter a number of days from 0 to 3650.'),
            'on', 'before', 'after' => FieldType::date($value),
            'between' => match ($type) {
                FieldType::Date => $pair($value, fn ($v) => FieldType::date($v)),
                FieldType::Money => $pair($value, fn ($v) => FieldType::decimal($v)),
                default => $pair($value, $number),
            },
            'overlaps' => $pair($value, fn ($v) => FieldType::decimal($v)),
            'min_gte', 'max_lte' => FieldType::decimal($value),
            'eq', 'ne', 'lt', 'lte', 'gt', 'gte' => $type === FieldType::Money ? FieldType::decimal($value) : $number($value),
            default => throw new FieldValueException("Unknown operator {$op}."),
        };
    }

    /* ── SQL ───────────────────────────────────────────────────────────── */

    public function builder(array $spec): Builder
    {
        $query = Record::query()->where('record_type_id', $this->type->id);

        match ($spec['archived']) {
            'only' => $query->whereNotNull('archived_at'),
            'include' => null,
            default => $query->whereNull('archived_at'),
        };

        if ($spec['q'] !== null) {
            $this->search($query, $spec['q']);
        }

        $rules = $spec['filters']['rules'];
        if ($rules !== []) {
            $boolean = $spec['filters']['match'] === 'any' ? 'or' : 'and';
            $query->where(function (Builder $group) use ($rules, $boolean) {
                foreach ($rules as $rule) {
                    $group->where(fn (Builder $q) => $this->applyRule($q, $rule), null, null, $boolean);
                }
            });
        }

        foreach ($spec['sort'] as $s) {
            [$sql, $bindings] = $this->sortExpression($s['field']);
            $query->orderByRaw("{$sql} ".strtoupper($s['dir']).' NULLS LAST', $bindings);
        }
        if ($spec['sort'] === []) {
            $query->orderByDesc('updated_at');
        }

        return $query->orderBy('id');
    }

    public function paginate(array $spec): LengthAwarePaginator
    {
        $page = $this->builder($spec)->paginate($spec['per_page'], ['*'], 'page', $spec['page']);

        if ($spec['fields'] !== null) {
            $keep = array_flip([...$spec['fields'], $this->type->title_field_key]);
            $page->getCollection()->each(fn (Record $r) => $r->setAttribute('values', array_intersect_key($r->values ?? [], $keep)));
        }

        return $page;
    }

    private function search(Builder $query, string $q): void
    {
        $like = '%'.self::escapeLike(mb_strtolower($q)).'%';
        $query->where(function (Builder $w) use ($like, $q) {
            $w->whereRaw("lower(title) LIKE ? ESCAPE '!'", [$like]);
            foreach ($this->fields as $key => $field) {
                $type = $field->fieldType();
                if ($type->searchable()) {
                    $w->orWhereRaw("lower(\"values\"->>?) LIKE ? ESCAPE '!'", [$key, $like]);
                } elseif ($type === FieldType::Select || $type === FieldType::MultiSelect) {
                    // Searching "interview" finds rows whose stage label contains it.
                    foreach ($field->config['options'] ?? [] as $o) {
                        if (str_contains(mb_strtolower($o['label']), mb_strtolower($q))) {
                            $w->orWhereRaw('"values" @> CAST(? AS jsonb)', [$this->containment($key, $type === FieldType::MultiSelect ? [$o['id']] : $o['id'])]);
                        }
                    }
                }
            }
        });
    }

    /**
     * Escape LIKE wildcards with "!", used as `ESCAPE '!'`. Not a backslash: PDO on PHP 8.3
     * reads '\' in SQL as an escaped quote, which hides the placeholders that follow.
     */
    public static function escapeLike(string $s): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $s);
    }

    private function containment(string $key, mixed $value): string
    {
        return json_encode([$key => $value]);
    }

    private function applyRule(Builder $q, array $rule): void
    {
        ['field' => $key, 'op' => $op, 'value' => $v] = $rule;

        if ($this->isSystem($key)) {
            $this->applySystemRule($q, $key, $op, $v);

            return;
        }

        $type = $this->fields[$key]->fieldType();
        $exists = ['"values"->? IS NOT NULL', [$key]];
        $contains = fn ($value) => ['"values" @> CAST(? AS jsonb)', [$this->containment($key, $value)]];

        if ($op === 'is_empty') {
            $q->whereRaw('"values"->? IS NULL', [$key]);

            return;
        }
        if ($op === 'not_empty') {
            $q->whereRaw(...$exists);

            return;
        }

        switch ($type) {
            case FieldType::Text:
            case FieldType::LongText:
            case FieldType::Url:
            case FieldType::Email:
                $this->textRule($q, 'lower("values"->>?)', [$key], $op, $v);
                break;

            case FieldType::Number:
                $this->compareRule($q, $this->numberExpr($key), $op, $v);
                break;

            case FieldType::Money:
                $op === 'currency_is'
                    ? $q->whereRaw('"values"->?->>\'currency\' = ?', [$key, $v])
                    : $this->compareRule($q, $this->amountExpr($key, 'amount'), $op, $v);
                break;

            case FieldType::MoneyRange:
                [$min, $minB] = $this->amountExpr($key, 'min');
                [$max, $maxB] = $this->amountExpr($key, 'max');
                match ($op) {
                    'currency_is' => $q->whereRaw('"values"->?->>\'currency\' = ?', [$key, $v]),
                    'min_gte' => $q->whereRaw("{$min} >= ?", [...$minB, $v]),
                    'max_lte' => $q->whereRaw("{$max} <= ?", [...$maxB, $v]),
                    'overlaps' => $q->whereRaw(
                        "\"values\"->? IS NOT NULL AND ({$min} IS NULL OR {$min} <= ?) AND ({$max} IS NULL OR {$max} >= ?)",
                        [$key, ...$minB, ...$minB, $v[1], ...$maxB, ...$maxB, $v[0]]
                    ),
                };
                break;

            case FieldType::Date:
                $this->dateRule($q, $this->dateExpr($key), $op, $v);
                break;

            case FieldType::Select:
                match ($op) {
                    'is' => $q->whereRaw(...$contains($v)),
                    'is_not' => $q->whereRaw('NOT ("values" @> CAST(? AS jsonb))', [$this->containment($key, $v)]),
                    'is_any_of' => $this->anyOf($q, fn ($id) => $this->containment($key, $id), $v, negate: false),
                    'is_none_of' => $this->anyOf($q, fn ($id) => $this->containment($key, $id), $v, negate: true),
                };
                break;

            case FieldType::MultiSelect:
                match ($op) {
                    // Missing documents: required has an option that ready lacks (empty required → never missing).
                    'not_superset_of_field' => $q->whereRaw(
                        'NOT (COALESCE("values"->?, CAST(\'[]\' AS jsonb)) @> COALESCE("values"->?, CAST(\'[]\' AS jsonb)))',
                        [$key, $v]
                    ),
                    'has_all' => $q->whereRaw(...$contains($v)),
                    'has_any' => $this->anyOf($q, fn ($id) => $this->containment($key, [$id]), $v, negate: false),
                    'has_none' => $this->anyOf($q, fn ($id) => $this->containment($key, [$id]), $v, negate: true),
                };
                break;

            case FieldType::Checkbox:
                $op === 'is_true'
                    ? $q->whereRaw(...$contains(true))
                    : $q->whereRaw('NOT ("values" @> CAST(? AS jsonb))', [$this->containment($key, true)]);
                break;
        }
    }

    private function applySystemRule(Builder $q, string $key, string $op, mixed $v): void
    {
        if ($key === '_title') {
            $this->textRule($q, 'lower(title)', [], $op, $v);

            return;
        }
        $column = $key === '_created_at' ? 'created_at' : 'updated_at';
        $this->dateRule($q, ["CAST({$column} AS date)", []], $op, $v);
    }

    private function textRule(Builder $q, string $expr, array $bindings, string $op, string $v): void
    {
        $like = '%'.self::escapeLike($v).'%';
        match ($op) {
            'contains' => $q->whereRaw("{$expr} LIKE ? ESCAPE '!'", [...$bindings, $like]),
            'not_contains' => $q->whereRaw("({$expr} IS NULL OR {$expr} NOT LIKE ? ESCAPE '!')", [...$bindings, ...$bindings, $like]),
            'equals' => $q->whereRaw("{$expr} = ?", [...$bindings, $v]),
        };
    }

    /** @param  array{0: string, 1: array}  $expr */
    private function compareRule(Builder $q, array $expr, string $op, mixed $v): void
    {
        [$sql, $b] = $expr;
        match ($op) {
            'eq' => $q->whereRaw("{$sql} = ?", [...$b, $v]),
            'ne' => $q->whereRaw("({$sql} IS NULL OR {$sql} <> ?)", [...$b, ...$b, $v]),
            'lt' => $q->whereRaw("{$sql} < ?", [...$b, $v]),
            'lte' => $q->whereRaw("{$sql} <= ?", [...$b, $v]),
            'gt' => $q->whereRaw("{$sql} > ?", [...$b, $v]),
            'gte' => $q->whereRaw("{$sql} >= ?", [...$b, $v]),
            'between' => $q->whereRaw("{$sql} BETWEEN ? AND ?", [...$b, $v[0], $v[1]]),
        };
    }

    /** @param  array{0: string, 1: array}  $expr */
    private function dateRule(Builder $q, array $expr, string $op, mixed $v): void
    {
        [$sql, $b] = $expr;
        $today = $this->today->format('Y-m-d');
        match ($op) {
            'on' => $q->whereRaw("{$sql} = CAST(? AS date)", [...$b, $v]),
            'before' => $q->whereRaw("{$sql} < CAST(? AS date)", [...$b, $v]),
            'after' => $q->whereRaw("{$sql} > CAST(? AS date)", [...$b, $v]),
            'between' => $q->whereRaw("{$sql} BETWEEN CAST(? AS date) AND CAST(? AS date)", [...$b, $v[0], $v[1]]),
            'within_next_days' => $q->whereRaw("{$sql} BETWEEN CAST(? AS date) AND CAST(? AS date)", [...$b, $today, $this->today->addDays($v)->format('Y-m-d')]),
            'within_last_days' => $q->whereRaw("{$sql} BETWEEN CAST(? AS date) AND CAST(? AS date)", [...$b, $this->today->subDays($v)->format('Y-m-d'), $today]),
            'past_due' => $q->whereRaw("{$sql} < CAST(? AS date)", [...$b, $today]),
        };
    }

    private function anyOf(Builder $q, callable $json, array $ids, bool $negate): void
    {
        $sql = implode(' OR ', array_fill(0, count($ids), '"values" @> CAST(? AS jsonb)'));
        $q->whereRaw(($negate ? 'NOT ' : '')."({$sql})", array_map($json, $ids));
    }

    /** @return array{0: string, 1: array} */
    private function numberExpr(string $key): array
    {
        return ["(CASE WHEN jsonb_typeof(\"values\"->?) = 'number' THEN CAST(\"values\"->>? AS numeric) END)", [$key, $key]];
    }

    /** @return array{0: string, 1: array} */
    private function amountExpr(string $key, string $part): array
    {
        return [
            "(CASE WHEN (\"values\"->?->>?) ~ '^[0-9]+[.][0-9]{2}\$' THEN CAST(\"values\"->?->>? AS numeric) END)",
            [$key, $part, $key, $part],
        ];
    }

    /** @return array{0: string, 1: array} */
    private function dateExpr(string $key): array
    {
        return ["(CASE WHEN (\"values\"->>?) ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}\$' THEN CAST(\"values\"->>? AS date) END)", [$key, $key]];
    }

    /** @return array{0: string, 1: array} */
    private function sortExpression(string $key): array
    {
        if ($this->isSystem($key)) {
            return match ($key) {
                '_title' => ['lower(title)', []],
                '_created_at' => ['created_at', []],
                default => ['updated_at', []],
            };
        }

        $field = $this->fields[$key];

        return match ($field->fieldType()) {
            FieldType::Number => $this->numberExpr($key),
            FieldType::Money => $this->amountExpr($key, 'amount'),
            FieldType::MoneyRange => $this->amountExpr($key, 'min'),
            FieldType::Date => $this->dateExpr($key),
            FieldType::Checkbox => ["(\"values\"->>? = 'true')", [$key]],
            FieldType::Select => $this->optionOrder($key, $field->config['options'] ?? []),
            default => ['lower("values"->>?)', [$key]],
        };
    }

    /** Sort a select by the position of its options (the workflow order), not alphabetically. */
    private function optionOrder(string $key, array $options): array
    {
        if ($options === []) {
            return ['NULL', []];
        }
        $cases = [];
        $bindings = [$key];
        foreach (array_values($options) as $i => $o) {
            $cases[] = 'WHEN ? THEN '.(int) $i;
            $bindings[] = $o['id'];
        }

        return ['(CASE "values"->>? '.implode(' ', $cases).' END)', $bindings];
    }
}
