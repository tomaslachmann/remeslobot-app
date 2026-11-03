<?php

namespace App\Support\Time;

use Illuminate\Support\Carbon;

/** Čas přečtený z databáze (řetězec nebo NULL) a sekundy do okamžiku, zaokrouhlené nahoru. */
final class DatabaseTime
{
    public static function parse(mixed $value): ?Carbon
    {
        return is_string($value) ? Carbon::parse($value) : null;
    }

    public static function secondsUntil(Carbon $time): int
    {
        return (int) ceil(now()->diffInSeconds($time, false));
    }
}
