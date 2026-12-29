<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * "Today" as the user sees it. The server runs in UTC, but due dates are calendar dates in the
 * user's own timezone, so every overdue / due-today rule must use the client's local date.
 *
 * The browser sends it as the X-Local-Date header on every API request. Real timezones span
 * UTC-12..UTC+14, so a genuine local date is always within one day of the UTC date. Anything
 * else is ignored and UTC "today" is used. (The dashboard's explicit ?date= is a separate
 * "show this day" query and is handled there.)
 */
final class LocalDate
{
    public static function today(?Request $request = null): CarbonImmutable
    {
        $request ??= request();
        $utc = CarbonImmutable::now('UTC')->startOfDay();

        $candidate = $request->header('X-Local-Date');
        if (! is_string($candidate) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $candidate)) {
            return $utc;
        }
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $candidate, 'UTC');

        return $date !== false && $date->format('Y-m-d') === $candidate && abs($date->diffInDays($utc, false)) <= 1
            ? $date
            : $utc;
    }

    public static function todayString(?Request $request = null): string
    {
        return self::today($request)->toDateString();
    }
}
