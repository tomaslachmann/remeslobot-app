<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use IntlTimeZone;
use InvalidArgumentException;
use LogicException;

/**
 * Časové pásmo firmy (ADR 0038): kanonický IANA název a převody mezi okamžikem
 * a místním datem a časem.
 */
final readonly class Timezone
{
    /** Místní čas H:i; 24:00 je konec dne. */
    public const TIME = '/\A(?:[01]\d|2[0-3]):[0-5]\d\z|\A24:00\z/';

    private function __construct(
        public string $name,
        private DateTimeZone $zone,
    ) {}

    /**
     * Přijme IANA název a vrátí kanonický (`Europe/Kiev` → `Europe/Kyiv`). Zpětně
     * kompatibilní názvy převádí ICU, takže nezávisí na tom, jestli databáze pásem
     * v PHP (vestavěná, nebo systémová bez `tzdata-legacy`) staré názvy zná.
     *
     * Odmítne názvy bez lomítka (`CET`, `EST`, `Poland`): zkratky by neznaly letní
     * čas nebo by podle verze ICU vedly na různá pásma. Odmítne i `Etc/GMT±N`
     * s obráceným znaménkem (`Etc/GMT+1` je −01:00). Aliasy UTC (`GMT0`, `Zulu`,
     * `Etc/GMT`, …) převede na `UTC`: mají stejný nulový posun bez letního času,
     * nic se tím neztratí a uloží se jediný název.
     */
    public static function fromName(string $name): self
    {
        /** @var array<string, int> $canonical */
        static $canonical = array_flip(DateTimeZone::listIdentifiers(DateTimeZone::ALL));

        $resolved = $name;

        // Kanonický název podle PHP bere přednost: ICU nemusí znát nejnovější pásma.
        if (! isset($canonical[$name])) {
            $iana = IntlTimeZone::getIanaID($name);

            $resolved = match (true) {
                $iana === 'Etc/UTC', $iana === 'Etc/GMT' => 'UTC',
                is_string($iana) && str_contains($name, '/') && isset($canonical[$iana]) => $iana,
                default => throw new InvalidArgumentException("Neznámé časové pásmo {$name}, čekám IANA název."),
            };
        }

        return new self($resolved, new DateTimeZone($resolved));
    }

    /**
     * Den firmy: kalendářní den, do kterého okamžik v tomto pásmu patří.
     */
    public function localDate(DateTimeInterface $instant): LocalDate
    {
        return LocalDate::fromString(DateTimeImmutable::createFromInterface($instant)->setTimezone($this->zone)->format('Y-m-d'));
    }

    /**
     * Místní datum a čas jako okamžik v UTC. Čas, který kvůli jarní změně neexistuje,
     * se přichytí k okamžiku přechodu. Čas, který se na podzim opakuje, dá výskyt
     * podle `$occurrence`.
     */
    public function instant(LocalDate $date, string $time, Occurrence $occurrence): CarbonImmutable
    {
        if (preg_match(self::TIME, $time) !== 1) {
            throw new InvalidArgumentException("Neplatný čas {$time}, čekám H:i.");
        }

        // Místní čas zapsaný jako by byl v UTC; okamžik je pak $wall minus posun, který v něm platí.
        $wall = (new DateTimeImmutable((string) $date, new DateTimeZone('UTC')))->getTimestamp()
            + (int) substr($time, 0, 2) * 3600 + (int) substr($time, 3, 2) * 60;

        // Posuny pásem jsou nejvýš kolem 15 hodin, okno ±2 dny pokryje každý výskyt.
        // První prvek je syntetický začátek okna s posunem, který v něm platí.
        $periods = $this->zone->getTransitions($wall - 2 * 86400, $wall + 2 * 86400);

        $found = [];
        $gap = null;

        foreach ($periods as $i => $period) {
            $candidate = $wall - $period['offset'];

            if ($candidate >= $period['ts'] && $candidate < ($periods[$i + 1]['ts'] ?? PHP_INT_MAX)) {
                $found[] = $candidate;
            }

            // Mezera: místní čas je po přechodu podle starého posunu, ale před ním podle nového.
            if ($i > 0 && $wall >= $period['ts'] + $periods[$i - 1]['offset'] && $wall < $period['ts'] + $period['offset']) {
                $gap = $period['ts'];
            }
        }

        $timestamp = match (true) {
            $found !== [] => $occurrence === Occurrence::First ? min($found) : max($found),
            $gap !== null => $gap,
            default => throw new LogicException("Čas {$date} {$time} v pásmu {$this->name} nejde převést."),
        };

        return CarbonImmutable::createFromTimestampUTC($timestamp);
    }
}
