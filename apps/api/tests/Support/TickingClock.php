<?php

namespace Tests\Support;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;

/** Hodiny posunou okamžik při každém čtení o sekundu. */
final class TickingClock
{
    public static function mutable(CarbonImmutable $start): void
    {
        Carbon::setTestNow(self::advance($start));
    }

    public static function immutable(CarbonImmutable $start): void
    {
        CarbonImmutable::setTestNow(self::advance($start));
    }

    /** @return Closure(): CarbonImmutable */
    private static function advance(CarbonImmutable $start): Closure
    {
        return function () use (&$start) {
            return $start = $start->addSecond();
        };
    }

    public static function reset(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }
}
