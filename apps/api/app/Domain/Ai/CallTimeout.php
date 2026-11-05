<?php

namespace App\Domain\Ai;

/**
 * Nejdéle, jak může trvat jedno volání modelu přes port: celkový timeout ovladače z konfigurace
 * (`ai.<ovladač>.timeout`, celé volání včetně opakování a streamu). Ovladač bez sítě (`fake`)
 * timeout nemá, je to 0.
 */
final class CallTimeout
{
    public static function seconds(): int
    {
        $timeout = config('ai.'.config()->string('ai.driver').'.timeout');

        return is_int($timeout) ? $timeout : 0;
    }
}
