<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use DateTimeZone;
use LogicException;

/**
 * Kalendářní den v časovém pásmu: převádí místní časy toho dne na okamžiky v UTC.
 * Přechody pásma načte jednou pro celý den, takže převod víc časů téhož dne
 * (úseky pracovní doby) je znovu nenačítá.
 */
final readonly class ZonedDay
{
    /** Místní půlnoc zapsaná jako by byla v UTC. */
    private int $midnight;

    /** @var list<array{ts: int, offset: int, ...}> */
    private array $periods;

    /**
     * @internal Den vzniká přes `Timezone::day()`, které předá pásmo z databáze pásem.
     */
    public function __construct(
        private DateTimeZone $zone,
        private LocalDate $date,
    ) {
        $this->midnight = $date->utcMidnight();

        // Posuny pásem jsou nejvýš kolem 15 hodin; okno o dva dny širší než den pokryje
        // každý výskyt každého času 00:00–24:00. První prvek je syntetický začátek okna
        // s posunem, který v něm platí. Pásmo z databáze pásem přechody má vždy (Timezone).
        $this->periods = $zone->getTransitions($this->midnight - 2 * 86400, $this->midnight + 3 * 86400)
            ?: throw new LogicException("Pásmo {$zone->getName()} nemá přechody.");
    }

    /**
     * Okamžiky, kdy místní čas nastane: [první výskyt, poslední výskyt]. Mimo podzimní
     * dvojí hodinu jsou stejné. Čas, který kvůli jarní změně neexistuje, se přichytí
     * k okamžiku přechodu.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public function occurrences(LocalTime $time): array
    {
        return $this->resolve($time, exclusiveEnd: false);
    }

    /**
     * Okamžiky, kdy končí úsek s vylučujícím koncem v místním čase: [v prvním výskytu,
     * ve druhém]. Konec navazuje na poslední minutu před ním, ne na čas samotný: v Praze
     * 2026-10-25 (02:00–03:00 dvakrát) končí úsek do 02:00 jen v prvním výskytu, protože
     * do dvojí hodiny nezasahuje, a úsek do 03:00 buď s prvním, nebo s druhým výskytem.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public function endOccurrences(LocalTime $time): array
    {
        return $this->resolve($time, exclusiveEnd: true);
    }

    /**
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function resolve(LocalTime $time, bool $exclusiveEnd): array
    {
        // Okamžik je místní čas zapsaný jako v UTC minus posun, který v něm platí.
        $wall = $this->midnight + $time->secondsSinceMidnight();

        // Začátek (místní čas) leží v intervalu [od, do), vylučující konec v (od, do]:
        // konec přesně v přechodu patří k období před ním.
        $within = fn (int $value, int $from, int $until): bool => $exclusiveEnd
            ? $value > $from && $value <= $until
            : $value >= $from && $value < $until;

        $found = [];
        $gap = null;

        foreach ($this->periods as $i => $period) {
            if ($within($wall - $period['offset'], $period['ts'], $this->periods[$i + 1]['ts'] ?? PHP_INT_MAX)) {
                $found[] = $wall - $period['offset'];
            }

            // Mezera: místní čas je po přechodu podle starého posunu, ale před ním podle nového.
            if ($i > 0 && $within($wall, $period['ts'] + $this->periods[$i - 1]['offset'], $period['ts'] + $period['offset'])) {
                $gap = $period['ts'];
            }
        }

        [$first, $last] = match (true) {
            $found !== [] => [min($found), max($found)],
            $gap !== null => [$gap, $gap],
            default => throw new LogicException("Čas {$this->date} {$time} v pásmu {$this->zone->getName()} nejde převést."),
        };

        return [CarbonImmutable::createFromTimestampUTC($first), CarbonImmutable::createFromTimestampUTC($last)];
    }
}
