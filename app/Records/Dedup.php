<?php

namespace App\Records;

use App\Fields\FieldType;
use App\Models\RecordType;
use Illuminate\Support\Str;

/**
 * Duplicate matching. Each tracker names the fields that identify a row (for example company
 * + role + posting URL); the key is a hash of their normalised values. A title alone is never
 * used. A row with any of those fields empty gets no key, so missing data never matches.
 */
class Dedup
{
    public const MAX_FIELDS = 5;

    /** Query parameters that only track where a link was clicked. */
    private const TRACKING_PARAMS = ['fbclid', 'gclid', 'gh_src', 'mc_cid', 'mc_eid', 'ref', 'referrer', 'source', 'src', 'trk', 'trackingid'];

    public static function key(RecordType $type, array $values): ?string
    {
        $fields = $type->liveFields();
        $parts = [];
        foreach ($type->dedup_fields ?? [] as $key) {
            $field = $fields[$key] ?? null;
            $value = $values[$key] ?? null;
            if ($field === null || $value === null) {
                return null;
            }
            $parts[] = $key.'='.self::normalise($field->fieldType(), $value);
        }

        return $parts === [] ? null : hash('sha256', implode("\x1F", $parts));
    }

    public static function normalise(FieldType $type, mixed $value): string
    {
        return match ($type) {
            FieldType::Url => self::url((string) $value),
            FieldType::Text, FieldType::Email => self::text((string) $value),
            default => is_scalar($value) ? (string) $value : json_encode($value),
        };
    }

    /** Case, accents, punctuation spacing and repeated whitespace do not make a different company. */
    public static function text(string $s): string
    {
        $s = Str::lower(Str::ascii($s));
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);

        return trim(preg_replace('/\s+/', ' ', $s));
    }

    /** Same page, same key: lower-case host without www., no tracking parameters, fragment or trailing slash. */
    public static function url(string $url): string
    {
        $p = parse_url(trim($url));
        if ($p === false || ! isset($p['host'])) {
            return self::text($url);
        }
        $host = preg_replace('/^www\./', '', strtolower($p['host']));
        $path = rtrim($p['path'] ?? '', '/');
        $query = '';
        if (isset($p['query'])) {
            parse_str($p['query'], $params);
            $params = array_filter(
                $params,
                fn ($k) => ! str_starts_with(strtolower((string) $k), 'utm_') && ! in_array(strtolower((string) $k), self::TRACKING_PARAMS, true),
                ARRAY_FILTER_USE_KEY
            );
            ksort($params);
            $query = $params ? '?'.http_build_query($params) : '';
        }

        return $host.$path.$query;
    }
}
