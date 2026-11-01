<?php

namespace App\Support\Time;

use DateInvalidTimeZoneException;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use IntlTimeZone;
use InvalidArgumentException;

/**
 * Časové pásmo firmy (ADR 0038): IANA název a převody mezi okamžikem a místním
 * datem a časem. Nový zápis vzniká přes `fromName` (ověřený a kanonický název),
 * uložená hodnota se čte přes `fromStored` (beze změny).
 */
final readonly class Timezone
{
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
     * Pásmo z uloženého názvu, bez ověření a kanonizace: název zůstane, jak byl uložený.
     * Jen pro čtení toho, co už jednou prošlo zápisem (`TimezoneCast::get`); název
     * z venku jde vždy přes `fromName`.
     *
     * Druhý konstruktor proto, že pravidla `fromName` se mění s verzí ICU a databáze
     * pásem i se zpřísněním (`CET`), a uložená hodnota se přesto musí přečíst a zase
     * uložit beze změny. Když databáze pásem v PHP název nezná (`Canada/East-Saskatchewan`
     * z ní zmizel, systémová tzdata bez `tzdata-legacy` nezná `Europe/Kiev`), vezme
     * pravidla z pásma, na které ho převádí ICU. Název, kterému nerozumí ani jedno,
     * jsou poškozená data a skončí výjimkou.
     */
    public static function fromStored(string $name): self
    {
        try {
            return new self($name, new DateTimeZone($name));
        } catch (DateInvalidTimeZoneException $e) {
            $iana = IntlTimeZone::getIanaID($name);

            if (! is_string($iana) || $iana === $name) {
                throw $e;
            }

            return new self($name, new DateTimeZone($iana));
        }
    }

    /**
     * Den firmy: kalendářní den, do kterého okamžik v tomto pásmu patří.
     */
    public function localDate(DateTimeInterface $instant): LocalDate
    {
        return LocalDate::fromString(DateTimeImmutable::createFromInterface($instant)->setTimezone($this->zone)->format('Y-m-d'));
    }

    /**
     * Kalendářní den v tomto pásmu, který převádí místní časy na okamžiky.
     */
    public function day(LocalDate $date): ZonedDay
    {
        return new ZonedDay($this->name, $this->zone, $date);
    }
}
