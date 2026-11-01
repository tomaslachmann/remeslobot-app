<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Pracovní doba firmy po dnech v týdnu v jejím časovém pásmu.
 * Ve státní svátek pracovní doba neexistuje.
 *
 * Změna času: čas v jarní mezeře (neexistující hodina) se přichytí k okamžiku
 * přechodu, takže se úsek jen zkrátí, a když z něj nic nezbude, vypadne; nikdy se
 * neprodlouží ani nepřekryje s dalším. V podzimní dvojí hodině vybere PHP podle pásma
 * první nebo druhý výskyt (Praha druhý, New York první); úseky jednoho dne se tím
 * nepřekryjí, jen délka úseku přes dvojí hodinu závisí na pásmu.
 */
final readonly class WorkingHours
{
    private const TIME = '/\A([01]\d|2[0-3]):[0-5]\d\z/';

    /** @var array<int, list<array{string, string}>> */
    public array $week;

    /**
     * @param  array<int, list<array{string, string}>>  $week  ISO den (1 = pondělí) => úseky ['07:00', '17:00']
     */
    public function __construct(
        public string $timezone,
        array $week,
    ) {
        // Jen IANA pásma (i zpětně kompatibilní názvy). Pevné offsety a zkratky
        // (`+01:00`, `CET`) by neznaly letní čas.
        if (! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new InvalidArgumentException("Neznámé časové pásmo {$timezone}, čekám IANA název.");
        }

        foreach ($week as $day => $ranges) {
            if ($day < 1 || $day > 7) {
                throw new InvalidArgumentException("Neplatný den v týdnu: {$day}.");
            }

            usort($ranges, fn (array $a, array $b) => strcmp($a[0], $b[0]));
            $previousEnd = null;

            foreach ($ranges as [$from, $to]) {
                if (! preg_match(self::TIME, $from) || ! preg_match(self::TIME, $to) || $from >= $to) {
                    throw new InvalidArgumentException("Neplatný úsek pracovní doby {$from}–{$to}.");
                }
                if ($previousEnd !== null && $from < $previousEnd) {
                    throw new InvalidArgumentException("Úseky pracovní doby se překrývají ({$from} < {$previousEnd}).");
                }
                $previousEnd = $to;
            }

            $week[$day] = $ranges;
        }

        $this->week = $week;
    }

    /**
     * Výchozí pracovní doba řemeslníka: pondělí až pátek 7:00–17:00.
     */
    public static function default(string $timezone): self
    {
        $weekday = [['07:00', '17:00']];

        return new self($timezone, [1 => $weekday, 2 => $weekday, 3 => $weekday, 4 => $weekday, 5 => $weekday]);
    }

    /**
     * Pracovní úseky v daný den jako okamžiky v UTC.
     *
     * @param  string  $date  Y-m-d
     * @return list<array{CarbonImmutable, CarbonImmutable}>
     */
    public function on(string $date, HolidayCalendar $holidays): array
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $this->timezone);

        if (! $day instanceof CarbonImmutable || $day->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException("Neplatné datum {$date}, čekám Y-m-d.");
        }

        $ranges = $this->week[$day->dayOfWeekIso] ?? [];

        // Den bez pracovní doby nepotřebuje svátky (ani pro rok mimo tabulku).
        if ($ranges === [] || $holidays->isHoliday($date)) {
            return [];
        }

        $result = [];

        foreach ($ranges as [$from, $to]) {
            $start = $this->instant($date, $from);
            $end = $this->instant($date, $to);

            if ($start < $end) {
                $result[] = [$start, $end];
            }
        }

        return $result;
    }

    /**
     * Místní čas jako okamžik v UTC. Čas, který kvůli jarní změně neexistuje,
     * PHP posune o celou mezeru dopředu; my ho přichytíme k okamžiku přechodu.
     */
    private function instant(string $date, string $time): CarbonImmutable
    {
        $local = CarbonImmutable::parse("{$date} {$time}", $this->timezone);

        if ($local->format('H:i') === $time) {
            return $local->utc();
        }

        // PHP čas z mezery posunul za přechod. Přechod je tedy poslední skutečný přechod
        // před posunutým časem (první prvek okna je syntetický začátek okna). Hledat od
        // půlnoci nejde: v pásmech, kde se čas mění o půlnoci, neexistuje ani ta.
        $windowStart = $local->getTimestamp() - 86400;
        $transitions = (new DateTimeZone($this->timezone))->getTransitions($windowStart, $local->getTimestamp());
        $last = null;

        foreach ($transitions as $transition) {
            if ($transition['ts'] > $windowStart) {
                $last = $transition['ts'];
            }
        }

        return $last === null ? $local->utc() : CarbonImmutable::createFromTimestampUTC($last);
    }
}
