<?php

namespace XeAgent;

/**
 * Time: budgets and limits run per day in this computer's own time zone (a "day" starts at local midnight).
 * Stored times are UTC "Y-m-d H:i:s". Tests set $now.
 */
final class Clock
{
    public static ?int $now = null;
    public static ?string $zone = null;

    public static function Now(): int
    {
        return self::$now ?? time();
    }

    /** "Y-m-d H:i:s" in UTC. */
    public static function Stamp(?int $t = null): string
    {
        return gmdate('Y-m-d H:i:s', $t ?? self::Now());
    }

    /** Today's date here ("Y-m-d"). */
    public static function Today(): string
    {
        return self::Day(self::Now());
    }

    public static function Day(int $t): string
    {
        return (new \DateTimeImmutable('@' . $t))->setTimezone(new \DateTimeZone(self::Zone()))->format('Y-m-d');
    }

    /** The $n days up to today, oldest first. @return list<string> */
    public static function LastDays(int $n): array
    {
        $today = new \DateTimeImmutable(self::Today(), new \DateTimeZone(self::Zone()));
        $days = [];
        for ($i = $n - 1; $i >= 0; $i--)
            $days[] = $today->modify("-$i days")->format('Y-m-d');
        return $days;
    }

    /** When today ends here (a Unix time): when budgets start again. */
    public static function Midnight(): int
    {
        $today = new \DateTimeImmutable(self::Today(), new \DateTimeZone(self::Zone()));
        return $today->modify('+1 day')->getTimestamp();
    }

    /** This computer's time zone: $TZ, /etc/localtime's target, /etc/timezone, else PHP's own setting. */
    public static function Zone(): string
    {
        if (self::$zone !== null)
            return self::$zone;
        $candidates = [ltrim((string)getenv('TZ'), ':')];
        $link = @readlink('/etc/localtime');
        if (is_string($link) && preg_match('~zoneinfo/(.+)$~', $link, $m))
            $candidates[] = $m[1];
        $candidates[] = trim((string)@file_get_contents('/etc/timezone'));
        $candidates[] = date_default_timezone_get();
        foreach ($candidates as $z)
            if ($z !== '' && in_array($z, \DateTimeZone::listIdentifiers(), true))
                return self::$zone = $z;
        return self::$zone = 'UTC';
    }
}
