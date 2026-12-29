<?php

namespace App\Fields;

use Illuminate\Support\Str;

/**
 * The single definition of a field type: which values it accepts, how a value is stored
 * (normalised), which filter operators it supports and whether it can be sorted.
 *
 * Normalised values are what is stored in `records.values`, so queries can cast them safely:
 *   text/long_text/url/email/date/select -> string, number -> int|float, checkbox -> bool,
 *   multi_select -> list<string>, money -> {amount: "0.00", currency},
 *   money_range -> {min?: "0.00", max?: "0.00", currency, period}.
 * An empty value normalises to null, which means "no value": the key is removed.
 *
 * Money is a per-record attribute (salary, stipend, tuition, fee). Nothing aggregates it.
 */
enum FieldType: string
{
    case Text = 'text';
    case LongText = 'long_text';
    case Number = 'number';
    case Money = 'money';
    case MoneyRange = 'money_range';
    case Date = 'date';
    case Select = 'select';
    case MultiSelect = 'multi_select';
    case Checkbox = 'checkbox';
    case Url = 'url';
    case Email = 'email';

    public const DEFAULT_CURRENCY = 'BDT';

    public const MAX_OPTIONS = 200;

    public const MAX_MULTI_VALUES = 50;

    /** The subset task custom fields support (their column is a database enum). */
    public const TASK_FIELD_TYPES = ['text', 'number', 'date', 'select', 'url', 'checkbox'];

    public const OPTION_COLORS = ['gray', 'red', 'orange', 'amber', 'green', 'teal', 'blue', 'indigo', 'purple', 'pink'];

    public const PERIODS = ['year', 'month', 'hour'];

    private const TEXT_MAX = 500;

    private const LONG_TEXT_MAX = 10000;

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $t) => $t->value, self::cases());
    }

    public function sortable(): bool
    {
        return ! in_array($this, [self::LongText, self::MultiSelect], true);
    }

    /** Included in free-text search. */
    public function searchable(): bool
    {
        return in_array($this, [self::Text, self::LongText, self::Url, self::Email], true);
    }

    /** Can be part of a tracker's duplicate-matching rule. */
    public function dedupable(): bool
    {
        return in_array($this, [self::Text, self::Number, self::Date, self::Select, self::Url, self::Email], true);
    }

    /** @return list<string> filter operators, besides is_empty / not_empty which every type has */
    public function operators(): array
    {
        $ops = match ($this) {
            self::Text, self::Url, self::Email => ['contains', 'not_contains', 'equals'],
            self::LongText => ['contains', 'not_contains'],
            self::Number => ['eq', 'ne', 'lt', 'lte', 'gt', 'gte', 'between'],
            self::Money => ['eq', 'lt', 'lte', 'gt', 'gte', 'between', 'currency_is'],
            self::MoneyRange => ['overlaps', 'min_gte', 'max_lte', 'currency_is'],
            self::Date => ['on', 'before', 'after', 'between', 'within_next_days', 'within_last_days', 'past_due'],
            self::Select => ['is', 'is_not', 'is_any_of', 'is_none_of'],
            self::MultiSelect => ['has_any', 'has_all', 'has_none', 'not_superset_of_field'],
            self::Checkbox => ['is_true', 'is_false'],
        };

        return $this === self::Checkbox ? $ops : [...$ops, 'is_empty', 'not_empty'];
    }

    /* ── Configuration ─────────────────────────────────────────────────── */

    /**
     * Validate and normalise a field's configuration. Unknown keys are dropped.
     *
     * @return array<string, mixed>
     */
    public function normaliseConfig(array $config): array
    {
        return match ($this) {
            self::Select, self::MultiSelect => ['options' => $this->normaliseOptions($config['options'] ?? [])],
            self::Money => array_filter([
                'currency' => self::currency($config['currency'] ?? null, self::DEFAULT_CURRENCY),
                'period' => isset($config['period']) ? self::period($config['period']) : null,
            ], fn ($v) => $v !== null),
            self::MoneyRange => [
                'currency' => self::currency($config['currency'] ?? null, self::DEFAULT_CURRENCY),
                'period' => self::period($config['period'] ?? 'year'),
            ],
            // Shown in the dashboard's "Follow-ups & deadlines" card.
            self::Date => ! empty($config['dashboard']) ? ['dashboard' => true] : [],
            default => [],
        };
    }

    /** @return list<array{id: string, label: string, color: ?string, group: ?string, archived: bool}> */
    private function normaliseOptions(mixed $options): array
    {
        if (! is_array($options) || ! array_is_list($options)) {
            throw new FieldValueException('Options must be a list.');
        }
        if (count($options) > self::MAX_OPTIONS) {
            throw new FieldValueException('A field can have at most '.self::MAX_OPTIONS.' options.');
        }

        $out = [];
        $labels = [];
        $ids = [];
        foreach ($options as $i => $o) {
            if (is_string($o)) {
                $o = ['label' => $o];
            }
            if (! is_array($o)) {
                throw new FieldValueException('Option '.($i + 1).' is not valid.');
            }
            $label = is_string($o['label'] ?? null) ? trim($o['label']) : '';
            if ($label === '' || mb_strlen($label) > 60) {
                throw new FieldValueException('Option '.($i + 1).' needs a label of at most 60 characters.');
            }
            $folded = mb_strtolower($label);
            if (isset($labels[$folded])) {
                throw new FieldValueException("The option \"{$label}\" appears twice.");
            }
            $labels[$folded] = true;

            $id = $o['id'] ?? null;
            if ($id === null) {
                $id = 'opt_'.Str::lower(Str::random(8));
            } elseif (! is_string($id) || ! preg_match('/^opt_[a-z0-9_]{3,40}$/', $id)) {
                throw new FieldValueException("The option \"{$label}\" has an invalid id.");
            }
            if (isset($ids[$id])) {
                throw new FieldValueException("The option id {$id} appears twice.");
            }
            $ids[$id] = true;

            $color = $o['color'] ?? null;
            if ($color !== null && ! in_array($color, self::OPTION_COLORS, true)) {
                throw new FieldValueException("The option \"{$label}\" has an unknown colour.");
            }
            $group = $o['group'] ?? null;
            if ($group !== null && ! in_array($group, ['open', 'closed'], true)) {
                throw new FieldValueException("The option \"{$label}\" has an unknown group (use open or closed).");
            }

            $out[] = ['id' => $id, 'label' => $label, 'color' => $color, 'group' => $group, 'archived' => (bool) ($o['archived'] ?? false)];
        }

        return $out;
    }

    /* ── Values ────────────────────────────────────────────────────────── */

    /**
     * Validate and normalise one value. Returns null for "no value".
     *
     * @throws FieldValueException with a message that can be shown to the user
     */
    public function normalise(mixed $raw, array $config): mixed
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }

        return match ($this) {
            self::Text => self::text($raw, self::TEXT_MAX),
            self::LongText => self::text($raw, self::LONG_TEXT_MAX),
            self::Number => self::number($raw),
            self::Money => $this->money($raw, $config),
            self::MoneyRange => $this->moneyRange($raw, $config),
            self::Date => self::date($raw),
            self::Select => $this->option($raw, $config),
            self::MultiSelect => $this->options($raw, $config),
            self::Checkbox => self::checkbox($raw),
            self::Url => self::url($raw),
            self::Email => self::email($raw),
        };
    }

    private static function text(mixed $raw, int $max): ?string
    {
        if (! is_string($raw) && ! is_int($raw) && ! is_float($raw)) {
            throw new FieldValueException('Enter text.');
        }
        $s = trim(str_replace("\r\n", "\n", (string) $raw));
        if (mb_strlen($s) > $max) {
            throw new FieldValueException("Use at most {$max} characters.");
        }

        return $s === '' ? null : $s;
    }

    private static function number(mixed $raw): int|float
    {
        if (is_string($raw)) {
            $raw = trim($raw);
            if (! preg_match('/^-?\d+(\.\d+)?$/', $raw)) {
                throw new FieldValueException('Enter a number.');
            }
            $raw = str_contains($raw, '.') ? (float) $raw : (int) $raw;
        }
        if (is_bool($raw) || ! (is_int($raw) || is_float($raw)) || ! is_finite((float) $raw)) {
            throw new FieldValueException('Enter a number.');
        }
        if (abs((float) $raw) >= 1e15) {
            throw new FieldValueException('That number is too large.');
        }

        return $raw;
    }

    /** "1200" / 1200 / 1200.5 -> "1200.50". Never a float in storage; never negative. */
    public static function decimal(mixed $raw): string
    {
        if (is_int($raw)) {
            $raw = (string) $raw;
        } elseif (is_float($raw)) {
            if (! is_finite($raw)) {
                throw new FieldValueException('Enter an amount.');
            }
            $raw = number_format($raw, 2, '.', '');
        }
        if (! is_string($raw) || ! preg_match('/^\d{1,13}(\.\d{1,2})?$/', trim($raw))) {
            throw new FieldValueException('Enter an amount of 0 or more with at most 2 decimal places.');
        }
        [$whole, $frac] = array_pad(explode('.', trim($raw)), 2, '');

        $whole = ltrim($whole, '0');

        return ($whole === '' ? '0' : $whole).'.'.str_pad($frac, 2, '0');
    }

    /** Amount in cents, for exact comparison without floats. */
    public static function cents(string $decimal): int
    {
        return (int) str_replace('.', '', $decimal);
    }

    private static function currency(mixed $raw, ?string $default): string
    {
        if ($raw === null || $raw === '') {
            if ($default === null) {
                throw new FieldValueException('Choose a currency.');
            }

            return $default;
        }
        $c = is_string($raw) ? strtoupper(trim($raw)) : '';
        if (! preg_match('/^[A-Z]{3}$/', $c)) {
            throw new FieldValueException('Use a 3-letter ISO currency code, such as BDT or EUR.');
        }

        return $c;
    }

    private static function period(mixed $raw): string
    {
        if (! in_array($raw, self::PERIODS, true)) {
            throw new FieldValueException('The period must be year, month or hour.');
        }

        return $raw;
    }

    /** @return array{amount: string, currency: string} */
    private function money(mixed $raw, array $config): array
    {
        $amount = is_array($raw) ? ($raw['amount'] ?? null) : $raw;
        if ($amount === null || $amount === '') {
            throw new FieldValueException('Enter an amount.');
        }

        return [
            'amount' => self::decimal($amount),
            'currency' => self::currency(is_array($raw) ? ($raw['currency'] ?? null) : null, $config['currency'] ?? self::DEFAULT_CURRENCY),
        ];
    }

    /** @return array{min?: string, max?: string, currency: string, period: string} */
    private function moneyRange(mixed $raw, array $config): ?array
    {
        if (! is_array($raw)) {
            throw new FieldValueException('Enter a minimum and/or maximum amount.');
        }
        $min = isset($raw['min']) && $raw['min'] !== '' ? self::decimal($raw['min']) : null;
        $max = isset($raw['max']) && $raw['max'] !== '' ? self::decimal($raw['max']) : null;
        if ($min === null && $max === null) {
            return null;
        }
        if ($min !== null && $max !== null && self::cents($min) > self::cents($max)) {
            throw new FieldValueException('The minimum is higher than the maximum.');
        }

        return array_filter([
            'min' => $min,
            'max' => $max,
            'currency' => self::currency($raw['currency'] ?? null, $config['currency'] ?? self::DEFAULT_CURRENCY),
            'period' => self::period($raw['period'] ?? ($config['period'] ?? 'year')),
        ], fn ($v) => $v !== null);
    }

    public static function date(mixed $raw): string
    {
        $s = is_string($raw) ? trim($raw) : '';
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new FieldValueException('Enter a date as YYYY-MM-DD.');
        }

        return $s;
    }

    /** Option ids that exist, archived ones included (old rows keep their value). */
    private static function optionIds(array $config): array
    {
        return array_column($config['options'] ?? [], 'id');
    }

    private function option(mixed $raw, array $config): string
    {
        if (! is_string($raw) || ! in_array($raw, self::optionIds($config), true)) {
            throw new FieldValueException('Choose one of the options.');
        }

        return $raw;
    }

    /** @return list<string>|null */
    private function options(mixed $raw, array $config): ?array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw new FieldValueException('Choose options from the list.');
        }
        $known = self::optionIds($config);
        $out = [];
        foreach ($raw as $id) {
            if (! is_string($id) || ! in_array($id, $known, true)) {
                throw new FieldValueException('Choose options from the list.');
            }
            $out[$id] = true;
        }
        if (count($out) > self::MAX_MULTI_VALUES) {
            throw new FieldValueException('Choose at most '.self::MAX_MULTI_VALUES.' options.');
        }
        // Stored in option order, so equal sets are equal JSON.
        $ordered = array_values(array_filter($known, fn ($id) => isset($out[$id])));

        return $ordered === [] ? null : $ordered;
    }

    private static function checkbox(mixed $raw): bool
    {
        return match (true) {
            is_bool($raw) => $raw,
            $raw === 1, $raw === '1', $raw === 'true' => true,
            $raw === 0, $raw === '0', $raw === 'false' => false,
            default => throw new FieldValueException('Use true or false.'),
        };
    }

    private static function url(mixed $raw): string
    {
        $s = is_string($raw) ? trim($raw) : '';
        $scheme = strtolower((string) parse_url($s, PHP_URL_SCHEME));
        if (mb_strlen($s) > 2000 || ! in_array($scheme, ['http', 'https'], true) || filter_var($s, FILTER_VALIDATE_URL) === false) {
            throw new FieldValueException('Enter a web address starting with http:// or https://.');
        }

        return $s;
    }

    private static function email(mixed $raw): string
    {
        $s = is_string($raw) ? strtolower(trim($raw)) : '';
        if (mb_strlen($s) > 255 || filter_var($s, FILTER_VALIDATE_EMAIL) === false) {
            throw new FieldValueException('Enter a valid email address.');
        }

        return $s;
    }

    /* ── Display and conversion ────────────────────────────────────────── */

    /** A plain-text rendering of a normalised value (used for conversion to text). */
    public function display(mixed $value, array $config): string
    {
        $labels = array_column($config['options'] ?? [], 'label', 'id');

        return match ($this) {
            self::Select => $labels[$value] ?? '',
            self::MultiSelect => implode(', ', array_map(fn ($id) => $labels[$id] ?? $id, (array) $value)),
            self::Checkbox => $value ? 'Yes' : 'No',
            self::Money => $value['amount'].' '.$value['currency'],
            self::MoneyRange => trim(($value['min'] ?? '').'–'.($value['max'] ?? ''), '–').' '.$value['currency'].' / '.$value['period'],
            default => (string) $value,
        };
    }

    /**
     * Convert a stored value of this type into the input for $target. The result is then
     * normalised by the target type, which rejects anything that does not fit.
     */
    public function convertTo(self $target, mixed $value, array $fromConfig, array $toConfig): mixed
    {
        if ($value === null) {
            return null;
        }

        return match (true) {
            $this === $target => $value,
            $target === self::Text, $target === self::LongText => $this->display($value, $fromConfig),
            $this === self::Select && $target === self::MultiSelect => [$value],
            $this === self::MultiSelect && $target === self::Select => count($value) === 1 ? $value[0] : throw new FieldValueException('Has more than one option.'),
            $this === self::Number && $target === self::Money => ['amount' => $value, 'currency' => $toConfig['currency'] ?? self::DEFAULT_CURRENCY],
            in_array($this, [self::Text, self::LongText], true) && in_array($target, [self::Select, self::MultiSelect], true) => $this->matchLabels($value, $toConfig, $target === self::MultiSelect),
            in_array($this, [self::Text, self::LongText], true) && in_array($target, [self::Url, self::Email, self::Number, self::Date], true) => $value,
            default => throw new FieldValueException("A {$this->value} field cannot be changed to {$target->value}."),
        };
    }

    /** "Applied" -> the option id labelled "Applied" (case-insensitive); lists split on ; or ,. */
    private function matchLabels(string $value, array $toConfig, bool $multi): string|array
    {
        $byLabel = [];
        foreach ($toConfig['options'] ?? [] as $o) {
            $byLabel[mb_strtolower($o['label'])] = $o['id'];
        }
        $parts = $multi ? preg_split('/\s*[;,]\s*/', trim($value)) : [trim($value)];
        $ids = [];
        foreach ($parts as $p) {
            $id = $byLabel[mb_strtolower($p)] ?? null;
            if ($id === null) {
                throw new FieldValueException("\"{$p}\" is not an option.");
            }
            $ids[] = $id;
        }

        return $multi ? $ids : $ids[0];
    }

    /** Conversions offered in the UI. Others are refused before any value is checked. */
    public function canConvertTo(self $target): bool
    {
        if ($this === $target) {
            return false;
        }
        if ($target === self::Text || $target === self::LongText) {
            return true;
        }

        return match ($this) {
            self::Text, self::LongText => in_array($target, [self::Select, self::MultiSelect, self::Url, self::Email, self::Number, self::Date], true),
            self::Select => $target === self::MultiSelect,
            self::MultiSelect => $target === self::Select,
            self::Number => $target === self::Money,
            default => false,
        };
    }
}
