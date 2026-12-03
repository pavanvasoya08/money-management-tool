<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/** Business dates (Y-m-d) in the configured display timezone, not UTC. */
final class BusinessDate
{
    public static function today(): string
    {
        return (new DateTimeImmutable('now', self::tz()))->format('Y-m-d');
    }

    public static function addDays(string $date, int $days): string
    {
        return (new DateTimeImmutable($date, self::tz()))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    /** A real calendar date in Y-m-d form (rejects 2026-02-30, 26-1-1, etc.). */
    /** First day of the month that is $months away from $date's month (Y-m-d). */
    public static function addMonths(string $date, int $months): string
    {
        return (new \DateTimeImmutable(substr($date, 0, 7) . '-01'))->modify(($months >= 0 ? '+' : '') . $months . ' months')->format('Y-m-d');
    }

    public static function isValid(string $date): bool
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $d !== false && $d->format('Y-m-d') === $date;
    }

    public static function format(?string $date): string
    {
        if ($date === null || $date === '') {
            return '—';
        }
        $fmt = (string) setting('date_format', 'd M Y');
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10), self::tz());
        return $d === false ? $date : $d->format($fmt);
    }

    /** A local business date-time ("Y-m-d H:i[:s]" or "Y-m-dTH:i") as a UTC timestamp for storage; null if invalid. */
    public static function localToUtc(string $local): ?string
    {
        $local = str_replace('T', ' ', trim($local));
        $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', strlen($local) === 16 ? $local . ':00' : $local, self::tz());
        if ($d === false || $d->format('Y-m-d H:i:s') !== (strlen($local) === 16 ? $local . ':00' : $local)) {
            return null;
        }
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function tz(): DateTimeZone
    {
        try {
            return new DateTimeZone((string) setting('timezone', 'Asia/Kolkata'));
        } catch (\Throwable) {
            return new DateTimeZone('Asia/Kolkata');
        }
    }
}
