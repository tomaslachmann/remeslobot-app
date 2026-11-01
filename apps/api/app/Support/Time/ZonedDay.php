<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

/**
 * Kalendářní den v časovém pásmu: převádí místní časy toho dne na okamžiky v UTC.
 * Přechody pásma načte jednou pro celý den, takže převod víc časů téhož dne
 * (úseky pracovní doby) je znovu nenačítá. Vzniká přes `Timezone::day`.
 */
final readonly class ZonedDay
{
    /** Místní půlnoc zapsaná jako by byla v UTC. */
    private int $midnight;

    /** @var list<array{ts: int, offset: int, ...}> */
    private array $periods;

    public function __construct(
        private string $timezone,
        DateTimeZone $zone,
        private LocalDate $date,
    ) {
        $this->midnight = (new DateTimeImmutable((string) $date, new DateTimeZone('UTC')))->getTimestamp();

        // Posuny pásem jsou nejvýš kolem 15 hodin; okno o dva dny širší než den pokryje
        // každý výskyt každého času 00:00–24:00. První prvek je syntetický začátek okna
        // s posunem, který v něm platí.
        $this->periods = $zone->getTransitions($this->midnight - 2 * 86400, $this->midnight + 3 * 86400);
    }

    /**
     * Místní čas jako okamžik v UTC. Čas, který kvůli jarní změně neexistuje, se
     * přichytí k okamžiku přechodu. Čas, který se na podzim opakuje, dá výskyt
     * podle `$occurrence`.
     */
    public function instant(LocalTime $time, Occurrence $occurrence): CarbonImmutable
    {
        // Okamžik je místní čas zapsaný jako v UTC minus posun, který v něm platí.
        $wall = $this->midnight + $time->secondsSinceMidnight();

        $found = [];
        $gap = null;

        foreach ($this->periods as $i => $period) {
            $candidate = $wall - $period['offset'];

            if ($candidate >= $period['ts'] && $candidate < ($this->periods[$i + 1]['ts'] ?? PHP_INT_MAX)) {
                $found[] = $candidate;
            }

            // Mezera: místní čas je po přechodu podle starého posunu, ale před ním podle nového.
            if ($i > 0 && $wall >= $period['ts'] + $this->periods[$i - 1]['offset'] && $wall < $period['ts'] + $period['offset']) {
                $gap = $period['ts'];
            }
        }

        $timestamp = match (true) {
            $found !== [] => $occurrence === Occurrence::First ? min($found) : max($found),
            $gap !== null => $gap,
            default => throw new LogicException("Čas {$this->date} {$time} v pásmu {$this->timezone} nejde převést."),
        };

        return CarbonImmutable::createFromTimestampUTC($timestamp);
    }
}
