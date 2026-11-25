<?php

namespace Tests\Support\Assistant;

use Tests\Support\Appointments;
use Tests\TestCase;

/**
 * „Teď“ testu i databáze tahů: hodiny databáze s testem necestují, takže tah se zakládá v daném čase přes
 * {@see Turns::startAt()} (jinak je test křehký). Spouštěč se zakládá znovu, aby šlo cestovat víckrát v jednom testu.
 */
final class TimeTravel
{
    /** Přesune „teď“ na místní čas firmy scény (`2026-11-09 10:00`, pásmo {@see Appointments::TIMEZONE}). */
    public static function to(TestCase $test, string $local): void
    {
        $now = Appointments::at($local);
        $test->travelTo($now);
        Turns::repairInserts();
        Turns::startAt($now);
    }
}
