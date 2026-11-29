<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * "Today" for the agents is the Tehran calendar day, whatever APP_TIMEZONE is. Day boundaries are built from
 * now('Asia/Tehran'); db*() converts them to the app time zone because query bindings are formatted as-is.
 */
final class TehranDay
{
    public const ZONE = 'Asia/Tehran';

    public static function start(): Carbon
    {
        return now(self::ZONE)->startOfDay();
    }

    public static function end(): Carbon
    {
        return now(self::ZONE)->endOfDay();
    }

    public static function dbStart(): Carbon
    {
        return self::start()->setTimezone(config('app.timezone'));
    }

    public static function dbEnd(): Carbon
    {
        return self::end()->setTimezone(config('app.timezone'));
    }

    /** @return 'overdue'|'today'|'upcoming' */
    public static function bucket(CarbonInterface $at): string
    {
        return $at->lt(self::start()) ? 'overdue' : ($at->lte(self::end()) ? 'today' : 'upcoming');
    }
}
