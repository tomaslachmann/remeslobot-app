<?php

namespace App\Domain\Files\Scanning;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use LogicException;

/**
 * Noční okno údržby antivirové kontroly (#160, rozhodnutí v #160): v něm se aktualizuje
 * databáze virů (služba `clamav-update`), nahrávání se odmítne s časem, kdy to zkusit znovu,
 * a čekající kontroly počkají na jeho konec. Začátek a délka jsou v `files.maintenance`.
 */
final class MaintenanceWindow
{
    /** Kolik sekund okno ještě potrvá, nebo null, když teď neběží. */
    public static function secondsLeft(): ?int
    {
        if (! Config::boolean('files.maintenance.enabled')) {
            return null;
        }
        $timezone = Config::string('files.maintenance.timezone');
        $minutes = Config::integer('files.maintenance.minutes');
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', Config::string('files.maintenance.start'), $time) !== 1 || $minutes < 1) {
            throw new LogicException('Okno údržby files.maintenance musí mít začátek HH:MM a kladnou délku.');
        }
        $now = CarbonImmutable::now($timezone);
        // Okno, které začalo dnes, nebo včera a přesahuje přes půlnoc.
        foreach ([$now, $now->subDay()] as $day) {
            $start = $day->setTime((int) $time[1], (int) $time[2]);
            $end = $start->addMinutes($minutes);
            if ($now->gte($start) && $now->lt($end)) {
                return (int) ceil($now->diffInSeconds($end));
            }
        }

        return null;
    }
}
