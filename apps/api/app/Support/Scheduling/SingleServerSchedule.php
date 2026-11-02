<?php

namespace App\Support\Scheduling;

use Illuminate\Console\Scheduling\Schedule;

/**
 * Každý naplánovaný příkaz běží za minutu jednou, i když scheduler běží ve víc replikách
 * (`onOneServer`, #118). Zámek drží databázová cache: sdílí ji všechny repliky a nezávisí
 * na `CACHE_STORE` (v testech `array`, ten by zamykal jen v jednom procesu). Naplánovaná
 * closure musí mít `name()`, jinak ji Laravel z `onOneServer` vynechá (test to hlídá).
 */
final class SingleServerSchedule
{
    public const LOCK_STORE = 'database';

    public static function configure(Schedule $schedule): void
    {
        $schedule->useCache(self::LOCK_STORE);
        Schedule::alwaysOnOneServer();
    }
}
