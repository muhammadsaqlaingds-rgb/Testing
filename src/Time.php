<?php
declare(strict_types=1);

use MongoDB\BSON\UTCDateTime;

/** All conversions between Mongo UTC dates and Pakistan local time. */
final class Time
{
    public static function tz(): DateTimeZone { return new DateTimeZone(Database::cfg('timezone')); }

    /** "2026-10-16T21:16:59" or "2026-10-16 21:16" (Pakistan time) -> UTCDateTime */
    public static function parse(?string $local): ?UTCDateTime
    {
        $local = trim((string)$local);
        if ($local === '') return null;
        $dt = new DateTimeImmutable($local, self::tz());
        return new UTCDateTime($dt->getTimestamp() * 1000);
    }

    /** UTCDateTime -> "2026-10-16T21:16:59" in Pakistan time (for inputs) */
    public static function toLocal($d): ?string
    {
        if (!$d instanceof UTCDateTime) return null;
        return $d->toDateTime()->setTimezone(self::tz())->format('Y-m-d\TH:i:s');
    }

    /** Business-day window for a date: [start, end) as UTCDateTime */
    public static function window(string $date): array
    {
        $s = new DateTimeImmutable($date . ' ' . Database::cfg('day_start'), self::tz());
        $e = (new DateTimeImmutable($date . ' ' . Database::cfg('day_end'), self::tz()))->modify('+1 day');
        return [new UTCDateTime($s->getTimestamp() * 1000), new UTCDateTime($e->getTimestamp() * 1000)];
    }

    /**
     * Shift window for a given shift date: [start, end) as UTCDateTime.
     * For night shifts (e.g. 21:00 -> 06:00, crossesMidnight=true), the shift on $date
     * starts on $date at startTime and ends on $date+1 at endTime.
     * Adds a small buffer (-1h start, +2h end) so early/late breaks stay in the shift.
     */
    public static function shiftWindow(string $date, string $startTime, string $endTime, bool $crossesMidnight): array
    {
        $s = (new DateTimeImmutable($date . ' ' . $startTime, self::tz()))->modify('-1 hour');
        $e = new DateTimeImmutable($date . ' ' . $endTime, self::tz());
        if ($crossesMidnight || $endTime <= $startTime) {
            $e = $e->modify('+1 day');
        }
        $e = $e->modify('+2 hours');
        return [new UTCDateTime($s->getTimestamp() * 1000), new UTCDateTime($e->getTimestamp() * 1000)];
    }

    /**
     * Determine which shift date a UTCDateTime belongs to given shift start/end times.
     * If the break occurs after midnight and before endTime (+2h buffer) on a night shift,
     * it belongs to the previous calendar day's shift.
     */
    public static function shiftDateForTime($d, string $startTime, string $endTime, bool $crossesMidnight): string
    {
        if (!$d instanceof UTCDateTime) return '';
        $local = $d->toDateTime()->setTimezone(self::tz());
        $date = $local->format('Y-m-d');
        if ($crossesMidnight || $endTime <= $startTime) {
            $cutoff = (new DateTimeImmutable($date . ' ' . $endTime, self::tz()))->modify('+2 hours');
            if ($local < $cutoff) {
                return $local->modify('-1 day')->format('Y-m-d');
            }
        }
        return $date;
    }

    public static function now(): UTCDateTime { return new UTCDateTime((int)(microtime(true) * 1000)); }
}
