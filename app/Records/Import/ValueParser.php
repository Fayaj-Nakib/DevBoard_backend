<?php

namespace App\Records\Import;

use App\Fields\FieldType;
use App\Fields\FieldValueException;
use App\Records\Dedup;
use Carbon\CarbonImmutable;

/**
 * Turns a spreadsheet cell into the input FieldType::normalise accepts. Values already in
 * stored form (from a DevBoard export) pass through unchanged.
 *
 *   dates     2027-03-31, 31/03/2027, 03/31/2027 (order asked once when ambiguous), 31.03.2027,
 *             31 Mar 2027, Mar 31, 2027, Excel serial numbers (46477)
 *   money     €52,000 · 52.000,00 EUR · 52k · USD 1,200.50 · 1 200 BDT
 *   ranges    60–75k EUR · 60k-75k · 60,000 to 75,000 USD / year · 60k+ · up to 75k
 *   checkbox  yes/no, y/n, true/false, 1/0, x, ✓/✗, checked/unchecked, on/off
 *   selects   option labels, ignoring case and punctuation (or option ids); lists split on ; or ,
 */
final class ValueParser
{
    public const DMY = 'dmy';

    public const MDY = 'mdy';

    private const SYMBOLS = ['€' => 'EUR', '$' => 'USD', '£' => 'GBP', '৳' => 'BDT', '¥' => 'JPY', '₹' => 'INR', 'Tk' => 'BDT'];

    /** Three-letter words that are not currency codes. */
    private const NOT_CURRENCY = ['per', 'and', 'max', 'min', 'the', 'for', 'est', 'gross', 'net'];

    private const TRUE = ['yes', 'y', 'true', '1', 'x', '✓', '✔', '☑', 'checked', 'on', 'ja', 'oui', 'si', 'sí'];

    private const FALSE = ['no', 'n', 'false', '0', '✗', '✘', '☐', 'unchecked', 'off', 'nein', 'non'];

    public function __construct(private ?string $dateOrder = null) {}

    /** @return mixed input for FieldType::normalise; null for an empty cell */
    public function parse(FieldType $type, mixed $raw, array $config): mixed
    {
        if (is_string($raw)) {
            $raw = self::unguard(trim($raw));
            if ($raw === '') {
                return null;
            }
        }
        if ($raw === null || $raw === []) {
            return null;
        }

        return match ($type) {
            FieldType::Text, FieldType::LongText => is_scalar($raw) && ! is_bool($raw) ? (string) $raw : throw new FieldValueException('Enter text.'),
            FieldType::Number => is_string($raw) ? $this->number($raw) : $raw,
            FieldType::Money => is_string($raw) || is_int($raw) || is_float($raw) ? $this->money((string) $raw, $config) : $raw,
            FieldType::MoneyRange => is_string($raw) ? $this->range($raw, $config) : $raw,
            FieldType::Date => $this->date($raw),
            FieldType::Select => $this->option($raw, $config),
            FieldType::MultiSelect => $this->options($raw, $config),
            FieldType::Checkbox => is_string($raw) ? $this->checkbox($raw) : $raw,
            FieldType::Url => is_string($raw) ? self::url($raw) : $raw,
            FieldType::Email => is_string($raw) ? preg_replace('/^mailto:/i', '', $raw) : $raw,
        };
    }

    /** Undo App\Support\CsvGuard: our CSV export adds one apostrophe before a formula-like cell. */
    public static function unguard(string $s): string
    {
        return preg_match("/^'+[=+\\-@\t\r]/", $s) ? substr($s, 1) : $s;
    }

    /* ── numbers and money ─────────────────────────────────────────────── */

    private function number(string $s): int|float|string
    {
        $neg = str_starts_with($s, '-');
        $amount = self::amount(ltrim($s, '-'));
        if ($amount === null) {
            return $s; // normalise() explains what is wrong
        }
        $n = str_contains($amount, '.') ? (float) $amount : (int) $amount;

        return $neg ? -$n : $n;
    }

    /**
     * "52,000" / "52.000,00" / "52 000" / "1,200.5" / "52k" / "1.2m" -> "52000" etc.; null if not a number.
     * One separator followed by exactly three digits is a thousands separator ("52,000", "52.000").
     */
    public static function amount(string $s): ?string
    {
        $s = str_replace(["\u{00A0}", "\u{202F}", ' ', "'", '_'], '', trim($s));
        $mult = 1;
        if (preg_match('/^(.*\d)\s*([kKmM])$/', $s, $m)) {
            $s = $m[1];
            $mult = strtolower($m[2]) === 'k' ? 1000 : 1000000;
        }
        if (! preg_match('/^\d[\d.,]*$/', $s)) {
            return null;
        }
        $lastDot = strrpos($s, '.');
        $lastComma = strrpos($s, ',');
        if ($lastDot !== false && $lastComma !== false) {
            $decimal = $lastDot > $lastComma ? '.' : ',';
        } elseif ($lastDot !== false || $lastComma !== false) {
            $sep = $lastDot !== false ? '.' : ',';
            $parts = explode($sep, $s);
            // "52,000" or "1.234.567": thousands. "52,5" / "1200.50": decimal.
            $decimal = count($parts) === 2 && strlen($parts[1]) !== 3 ? $sep : null;
        } else {
            $decimal = null;
        }
        $thousands = $decimal === '.' ? ',' : ($decimal === ',' ? '.' : null);
        if ($thousands !== null) {
            $s = str_replace($thousands, '', $s);
        }
        if ($decimal === null) {
            $s = str_replace([',', '.'], '', $s);
        } elseif ($decimal === ',') {
            $s = str_replace(',', '.', $s);
        }
        if (! preg_match('/^\d+(\.\d+)?$/', $s)) {
            return null;
        }
        if ($mult === 1) {
            return $s;
        }
        // Scale without floats: "1.2" * 1000 = "1200".
        [$whole, $frac] = array_pad(explode('.', $s), 2, '');
        $digits = $mult === 1000 ? 3 : 6;
        $frac = str_pad($frac, $digits, '0');
        $out = ltrim($whole.substr($frac, 0, $digits), '0') ?: '0';
        $rest = rtrim(substr($frac, $digits), '0');

        return $rest === '' ? $out : $out.'.'.$rest;
    }

    /** Find and remove a currency symbol or ISO code: ["52,000", "EUR"]. */
    public static function splitCurrency(string $s): array
    {
        $currency = null;
        foreach (self::SYMBOLS as $sym => $code) {
            if (str_contains($s, $sym)) {
                $currency = $code;
                $s = str_replace($sym, ' ', $s);
                break;
            }
        }
        preg_match_all('/\b([A-Za-z]{3})\b/', $s, $all);
        foreach ($all[1] as $word) {
            if (! in_array(strtolower($word), self::NOT_CURRENCY, true)) {
                $currency = strtoupper($word);
                $s = preg_replace('/\b'.preg_quote($word, '/').'\b/', ' ', $s, 1);
                break;
            }
        }

        return [trim($s), $currency];
    }

    private function money(string $s, array $config): array
    {
        [$rest, $currency] = self::splitCurrency($s);
        $amount = self::amount($rest);
        if ($amount === null) {
            throw new FieldValueException("\"{$s}\" is not an amount.");
        }

        return ['amount' => self::twoDecimals($amount), 'currency' => $currency ?? ($config['currency'] ?? FieldType::DEFAULT_CURRENCY)];
    }

    private static function twoDecimals(string $amount): string
    {
        if (! str_contains($amount, '.')) {
            return $amount;
        }
        [$w, $f] = explode('.', $amount);

        return strlen($f) <= 2 ? $amount : $w.'.'.substr($f, 0, 2);
    }

    private function range(string $s, array $config): array
    {
        $period = null;
        if (preg_match('~\s*(/|per|a|an)\s*(year|yr|annum|month|mo|hour|hr|h)\b\.?~i', $s, $m)) {
            $period = match (strtolower($m[2])) {
                'month', 'mo' => 'month',
                'hour', 'hr', 'h' => 'hour',
                default => 'year',
            };
            $s = str_replace($m[0], ' ', $s);
        }
        [$rest, $currency] = self::splitCurrency($s);
        $rest = trim($rest);

        $min = $max = null;
        if (preg_match('/^(?:up\s*to|max(?:imum)?|<=?)\s*(.+)$/i', $rest, $m)) {
            $max = $m[1];
        } elseif (preg_match('/^(.+?)\s*\+$/', $rest, $m) || preg_match('/^(?:from|min(?:imum)?|>=?)\s*(.+)$/i', $rest, $m)) {
            $min = $m[1];
        } else {
            $parts = preg_split('/\s*(?:–|—|-|\bto\b)\s*/iu', $rest);
            if (count($parts) === 2) {
                [$min, $max] = $parts;
                // "60–75k": the suffix belongs to both ends.
                if (preg_match('/[kKmM]$/', $max) && ! preg_match('/[kKmM]$/', $min)) {
                    $min .= substr($max, -1);
                }
            } elseif (count($parts) === 1) {
                $min = $parts[0];
            }
        }
        $minA = $min === null ? null : self::amount($min);
        $maxA = $max === null ? null : self::amount($max);
        if (($min !== null && $minA === null) || ($max !== null && $maxA === null) || ($minA === null && $maxA === null)) {
            throw new FieldValueException("\"{$s}\" is not a range such as 60–75k EUR.");
        }

        return array_filter([
            'min' => $minA === null ? null : self::twoDecimals($minA),
            'max' => $maxA === null ? null : self::twoDecimals($maxA),
            'currency' => $currency ?? ($config['currency'] ?? FieldType::DEFAULT_CURRENCY),
            'period' => $period ?? ($config['period'] ?? 'year'),
        ], fn ($v) => $v !== null);
    }

    /* ── dates ─────────────────────────────────────────────────────────── */

    private function date(mixed $raw): string
    {
        // Excel serial dates (days since 1899-12-30), as numbers or numeric strings.
        if (is_int($raw) || is_float($raw) || (is_string($raw) && preg_match('/^\d{5}(\.\d+)?$/', $raw))) {
            $n = (int) floor((float) $raw);
            if ($n >= 10000 && $n <= 99999) {
                return CarbonImmutable::create(1899, 12, 30, 0, 0, 0, 'UTC')->addDays($n)->format('Y-m-d');
            }
            throw new FieldValueException("\"{$raw}\" is not a date.");
        }
        if (! is_string($raw)) {
            throw new FieldValueException('Enter a date.');
        }
        $s = $raw;

        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[T ].*)?$/', $s, $m) || preg_match('#^(\d{4})/(\d{1,2})/(\d{1,2})$#', $s, $m)) {
            return self::ymd((int) $m[1], (int) $m[2], (int) $m[3], $s);
        }
        if (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{2}|\d{4})$#', $s, $m)) {
            [$a, $b, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            $y = $y < 100 ? 2000 + $y : $y;
            // Dots are always day.month (German and others).
            if (str_contains($s, '.')) {
                return self::ymd($y, $b, $a, $s);
            }
            if ($a > 12 && $b <= 12) {
                return self::ymd($y, $b, $a, $s);
            }
            if ($b > 12 && $a <= 12) {
                return self::ymd($y, $a, $b, $s);
            }
            if ($a === $b) {
                return self::ymd($y, $a, $b, $s);
            }

            return match ($this->dateOrder) {
                self::DMY => self::ymd($y, $b, $a, $s),
                self::MDY => self::ymd($y, $a, $b, $s),
                default => throw new AmbiguousDateException,
            };
        }
        // Month names: "31 Mar 2027", "Mar 31, 2027", "31-Mar-27", "March 31 2027".
        // Two-digit years ("31-Mar-27") only through the y formats: Y would read them as year 27.
        foreach (['!j M Y', '!j F Y', '!M j, Y', '!F j, Y', '!M j Y', '!F j Y', '!j-M-Y', '!j-M-y', '!j M y', '!D, j M Y'] as $format) {
            $d = \DateTimeImmutable::createFromFormat($format, $s);
            $errors = \DateTimeImmutable::getLastErrors();
            $clean = $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
            if ($d !== false && $clean && (int) $d->format('Y') >= 1900) {
                return $d->format('Y-m-d');
            }
        }
        throw new FieldValueException("\"{$s}\" is not a date. Use 2027-03-31 or 31/03/2027.");
    }

    private static function ymd(int $y, int $m, int $d, string $raw): string
    {
        if (! checkdate($m, $d, $y)) {
            throw new FieldValueException("\"{$raw}\" is not a real date.");
        }

        return sprintf('%04d-%02d-%02d', $y, $m, $d);
    }

    /** Whether a cell is a d/m vs m/d ambiguous date (both parts 12 or less). */
    public static function isAmbiguousDate(mixed $raw): bool
    {
        return is_string($raw) && preg_match('#^(\d{1,2})/(\d{1,2})/(\d{2}|\d{4})$#', trim($raw), $m) === 1
            && (int) $m[1] <= 12 && (int) $m[2] <= 12 && $m[1] !== $m[2];
    }

    /* ── options, checkboxes, links ────────────────────────────────────── */

    /** @return array<string, string> folded label (and id) => option id */
    private static function optionIndex(array $config): array
    {
        $index = [];
        foreach ($config['options'] ?? [] as $o) {
            $index[$o['id']] = $o['id'];
            $index[Dedup::text($o['label'])] = $o['id'];
        }

        return $index;
    }

    private function option(mixed $raw, array $config): string
    {
        if (! is_scalar($raw)) {
            throw new FieldValueException('Choose one of the options.');
        }
        $s = (string) $raw;
        $id = self::optionIndex($config)[$s] ?? self::optionIndex($config)[Dedup::text($s)] ?? null;

        return $id ?? throw new UnknownOptionException([$s]);
    }

    /** @return list<string> */
    private function options(mixed $raw, array $config): array
    {
        $index = self::optionIndex($config);
        if (is_string($raw)) {
            // A whole cell that is one label (even with a comma in it) wins over splitting.
            if (isset($index[$raw]) || isset($index[Dedup::text($raw)])) {
                return [$index[$raw] ?? $index[Dedup::text($raw)]];
            }
            $raw = preg_split('/\s*[;,|\n]\s*/', $raw, -1, PREG_SPLIT_NO_EMPTY);
        }
        if (! is_array($raw)) {
            throw new FieldValueException('Choose options from the list.');
        }
        $ids = [];
        $unknown = [];
        foreach ($raw as $part) {
            $part = trim((string) $part);
            if ($part === '') {
                continue;
            }
            $id = $index[$part] ?? $index[Dedup::text($part)] ?? null;
            if ($id === null) {
                $unknown[] = $part;
            } else {
                $ids[] = $id;
            }
        }
        if ($unknown !== []) {
            throw new UnknownOptionException(array_values(array_unique($unknown)));
        }

        return array_values(array_unique($ids));
    }

    private function checkbox(string $s): bool
    {
        $v = mb_strtolower($s);

        return match (true) {
            in_array($v, self::TRUE, true) => true,
            in_array($v, self::FALSE, true) => false,
            default => throw new FieldValueException("\"{$s}\" is not yes or no."),
        };
    }

    /** "example.com/jobs/1" -> "https://example.com/jobs/1". */
    private static function url(string $s): string
    {
        if (! preg_match('#^[a-z][a-z0-9+.\-]*://#i', $s) && preg_match('/^[\w\-]+(\.[\w\-]+)+(\/\S*)?$/u', $s)) {
            return 'https://'.$s;
        }

        return $s;
    }
}
