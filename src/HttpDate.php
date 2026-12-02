<?php

declare(strict_types=1);

namespace Yilmazmurad\CacheFresh;

/**
 * HTTP-date parsing and formatting (RFC 9110 §5.6.7).
 *
 * Accepts the preferred IMF-fixdate format and the two obsolete formats
 * (RFC 850 and ANSI C asctime()) that recipients are required to understand.
 */
final class HttpDate
{
    private const array MONTHS = [
        'Jan' => 1, 'Feb' => 2, 'Mar' => 3, 'Apr' => 4, 'May' => 5, 'Jun' => 6,
        'Jul' => 7, 'Aug' => 8, 'Sep' => 9, 'Oct' => 10, 'Nov' => 11, 'Dec' => 12,
    ];

    private const string IMF_FIXDATE = '/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), (\d{2}) ([A-Z][a-z]{2}) (\d{4}) (\d{2}):(\d{2}):(\d{2}) GMT$/';

    private const string RFC850 = '/^(?:Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday), (\d{2})-([A-Z][a-z]{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2}) GMT$/';

    private const string ASCTIME = '/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun) ([A-Z][a-z]{2}) ([ \d]\d) (\d{2}):(\d{2}):(\d{2}) (\d{4})$/';

    private function __construct()
    {
    }

    /**
     * Parses an HTTP-date into a Unix timestamp, or returns null when the value is invalid.
     *
     * @param int|null $now reference time used to resolve two-digit RFC 850 years (defaults to time())
     */
    public static function parse(string $value, ?int $now = null): ?int
    {
        $value = trim($value);

        if (1 === preg_match(self::IMF_FIXDATE, $value, $m)) {
            return self::build((int) $m[3], $m[2], (int) $m[1], (int) $m[4], (int) $m[5], (int) $m[6]);
        }

        if (1 === preg_match(self::RFC850, $value, $m)) {
            // RFC 9110: a two-digit year that appears to be more than 50 years in the
            // future is interpreted as the most recent past year with the same digits.
            $currentYear = (int) gmdate('Y', $now ?? time());
            $year = intdiv($currentYear, 100) * 100 + (int) $m[3];
            if ($year > $currentYear + 50) {
                $year -= 100;
            }

            return self::build($year, $m[2], (int) $m[1], (int) $m[4], (int) $m[5], (int) $m[6]);
        }

        if (1 === preg_match(self::ASCTIME, $value, $m)) {
            return self::build((int) $m[6], $m[1], (int) trim($m[2]), (int) $m[3], (int) $m[4], (int) $m[5]);
        }

        return null;
    }

    /**
     * Formats a Unix timestamp as an IMF-fixdate, e.g. "Sun, 06 Nov 1994 08:49:37 GMT".
     */
    public static function format(int $timestamp): string
    {
        return gmdate('D, d M Y H:i:s', $timestamp).' GMT';
    }

    private static function build(int $year, string $month, int $day, int $hour, int $minute, int $second): ?int
    {
        $monthNumber = self::MONTHS[$month] ?? null;
        if (null === $monthNumber || !checkdate($monthNumber, $day, $year)) {
            return null;
        }
        // RFC 9110 allows a leap second (60), which is folded into the next minute.
        if ($hour > 23 || $minute > 59 || $second > 60) {
            return null;
        }

        $timestamp = gmmktime($hour, $minute, $second, $monthNumber, $day, $year);

        return false === $timestamp ? null : $timestamp;
    }
}
