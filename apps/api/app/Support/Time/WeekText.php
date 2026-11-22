<?php

namespace App\Support\Time;

/**
 * Týden ve tvaru {@see WorkingHours} česky pro text člověku a modelu: zkratky dnů a úsek „08:00–18:00“. Jediné místo
 * toho formátu pro čas ve složce (`DossierClock`) i kanonickou větu okna zpráv (`InitiationWindowKind`, review #1302).
 */
final class WeekText
{
    /** Dny týdne podle ISO (1 = pondělí), jak je píše člověk. */
    public const array DAYS = [1 => 'po', 2 => 'út', 3 => 'st', 4 => 'čt', 5 => 'pá', 6 => 'so', 7 => 'ne'];

    /**
     * Úsek dne („08:00–18:00“).
     *
     * @param  array{string, string}  $range
     */
    public static function range(array $range): string
    {
        return "{$range[0]}–{$range[1]}";
    }
}
