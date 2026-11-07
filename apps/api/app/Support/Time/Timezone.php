<?php

namespace App\Support\Time;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use IntlTimeZone;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Časové pásmo firmy (ADR 0038): IANA název a převody mezi okamžikem a místním
 * datem a časem. Nový zápis vzniká přes `fromName` (ověřený a kanonický název),
 * uložená hodnota se čte přes `fromStored` (název beze změny). Obě cesty kanonizují
 * stejně, takže hodnota vždy nese pravidla pásma z databáze pásem, nikdy zkratku
 * ani pevný posun.
 */
final readonly class Timezone
{
    private function __construct(
        public string $name,
        private DateTimeZone $zone,
    ) {}

    /**
     * Přijme IANA název a vrátí kanonický (`Europe/Kiev` → `Europe/Kyiv`).
     */
    public static function fromName(string $name): self
    {
        $canonical = self::canonical($name) ?? throw new InvalidArgumentException("Neznámé časové pásmo {$name}, čekám IANA název.");

        return new self($canonical, new DateTimeZone($canonical));
    }

    /**
     * Pásmo z uloženého názvu: pravidla podle kanonického pásma, název zůstane, jak
     * byl uložený, takže čtení a uložení modelu hodnotu nezmění. Jen pro čtení toho,
     * co už jednou prošlo zápisem (`TimezoneCast::get`); název z venku jde přes `fromName`.
     *
     * Název, který kanonizace odmítne (zkratka, pevný posun, překlep), jsou
     * poškozená data: zápisem projít nemohl.
     */
    public static function fromStored(string $name): self
    {
        $canonical = self::canonical($name) ?? throw new UnexpectedValueException("Uložené časové pásmo {$name} není IANA název, data jsou poškozená.");

        return new self($name, new DateTimeZone($canonical));
    }

    /**
     * Den firmy: kalendářní den, do kterého okamžik v tomto pásmu patří.
     */
    public function localDate(DateTimeInterface $instant): LocalDate
    {
        return LocalDate::fromString(DateTimeImmutable::createFromInterface($instant)->setTimezone($this->zone)->format('Y-m-d'));
    }

    /**
     * První a poslední místní den, do kterých rozsah zasahuje; konec rozsahu je vylučující.
     *
     * @return array{LocalDate, LocalDate}
     */
    public function localDays(TimeRange $range): array
    {
        return [$this->localDate($range->start), $this->localDate($range->end->subMicrosecond())];
    }

    /**
     * Kalendářní den v tomto pásmu, který převádí místní časy na okamžiky.
     */
    public function day(LocalDate $date): ZonedDay
    {
        return new ZonedDay($this->zone, $date);
    }

    /**
     * Celé místní dny od `$first` do `$last` (včetně) jako interval okamžiků: od půlnoci prvního
     * dne do konce posledního.
     */
    public function days(LocalDate $first, LocalDate $last): TimeRange
    {
        [$start] = $this->day($first)->occurrences(LocalTime::fromString('00:00'));
        [, $end] = $this->day($last)->endOccurrences(LocalTime::fromString('24:00'));

        return new TimeRange($start, $end);
    }

    /**
     * Kanonický IANA název, nebo null, když název pásmo z databáze pásem neoznačuje.
     *
     * Zpětně kompatibilní názvy převádí ICU, takže nezávisí na tom, jestli databáze
     * pásem v PHP (vestavěná, nebo systémová bez `tzdata-legacy`) staré názvy zná.
     * Odmítne názvy bez lomítka (`CET`, `EST`, `Poland`): zkratky by neznaly letní
     * čas nebo by podle verze ICU vedly na různá pásma. Odmítne i pevný posun
     * (`+02:00`) a `Etc/GMT±N` s obráceným znaménkem (`Etc/GMT+1` je −01:00).
     * Aliasy UTC (`GMT0`, `Zulu`, `Etc/GMT`, …) převede na `UTC`: mají stejný nulový
     * posun bez letního času, nic se tím neztratí a uloží se jediný název.
     */
    private static function canonical(string $name): ?string
    {
        /** @var array<string, int> $canonical */
        static $canonical = array_flip(DateTimeZone::listIdentifiers(DateTimeZone::ALL));

        // Kanonický název podle PHP bere přednost: ICU nemusí znát nejnovější pásma.
        if (isset($canonical[$name])) {
            return $name;
        }

        $iana = IntlTimeZone::getIanaID($name);

        return match (true) {
            $iana === 'Etc/UTC', $iana === 'Etc/GMT' => 'UTC',
            is_string($iana) && str_contains($name, '/') && isset($canonical[$iana]) => $iana,
            default => null,
        };
    }
}
