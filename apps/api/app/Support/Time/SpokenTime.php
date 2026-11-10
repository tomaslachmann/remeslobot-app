<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use IntlDateFormatter;

/**
 * Okamžik česky pro text člověku, v pásmu firmy („úterý 10. 11. v 10:00“, ICU), den bez času
 * („pondělí 2. 11.“) a datum číslem („14. 9.“, {@see numericDate()}): jediné místo těch formátů
 * pro šablony zpráv i zprávy řemeslníkovi. Do věty s předložkou, jak ho řekne člověk, jdou
 * {@see on()} a {@see onDay()}.
 */
final class SpokenTime
{
    /** Den v týdnu s předložkou podle ISO čísla dne. */
    private const array ON_WEEKDAY = [1 => 'v pondělí', 2 => 'v úterý', 3 => 've středu', 4 => 've čtvrtek', 5 => 'v pátek', 6 => 'v sobotu', 7 => 'v neděli'];

    /** Hodiny, před kterými se říká „ve“ („ve dvě“, „ve čtrnáct“, „ve dvacet“). */
    private const array HOURS_WITH_VE = [2, 3, 4, 12, 13, 14, 20, 21, 22, 23];

    public static function of(CarbonImmutable $at, Timezone $timezone): string
    {
        return self::formatted($at->toDateTimeImmutable(), $timezone, "EEEE d. M. 'v' H:mm");
    }

    /** Den v týdnu česky („čtvrtek“) v pásmu, které okamžik nese. */
    public static function weekday(CarbonImmutable $at): string
    {
        $czech = $at->locale('cs');

        return $czech instanceof CarbonImmutable ? $czech->dayName : '';
    }

    /** Okamžik i s rokem, v pásmu firmy („pondělí 9. 11. 2026, 14:05“): diktát, kde na roku záleží. */
    public static function withYear(DateTimeImmutable $at, Timezone $timezone): string
    {
        return self::formatted($at, $timezone, 'EEEE d. M. yyyy, H:mm');
    }

    /** Okamžik do věty s předložkou, v pásmu firmy („ve středu 11. listopadu ve 14:00“). */
    public static function on(CarbonImmutable $at, Timezone $timezone): string
    {
        return self::onSameDay([$at], $timezone);
    }

    /**
     * Víc okamžiků téhož dne do věty, den jen jednou („v pondělí 16. listopadu v 8:00, v 10:00 nebo ve 13:00“).
     *
     * @param  non-empty-list<CarbonImmutable>  $times
     */
    public static function onSameDay(array $times, Timezone $timezone): string
    {
        $hours = array_map(fn (CarbonImmutable $at): string => self::atHour($at, $timezone), $times);
        $last = array_pop($hours);

        return self::onDay($timezone->localDate($times[0])).' '.($hours === [] ? $last : implode(', ', $hours)." nebo {$last}");
    }

    /** Okno téhož dne do věty, v pásmu firmy („ve středu 18. listopadu od 8:00 do 16:00“). */
    public static function between(TimeRange $during, Timezone $timezone): string
    {
        return self::onDay($timezone->localDate($during->start)).' od '.$during->start->setTimezone($timezone->name)->format('G:i').' do '.$during->end->setTimezone($timezone->name)->format('G:i');
    }

    /** Den do věty s předložkou („v pátek 13. listopadu“); měsíc slovem, aby věta mohla pokračovat i skončit. */
    public static function onDay(LocalDate $date): string
    {
        $formatter = new IntlDateFormatter('cs_CZ', IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, 'd. MMMM');

        return self::ON_WEEKDAY[$date->dayOfWeek()].' '.$formatter->format($date->utcMidnight());
    }

    /** Kalendářní den česky pro text člověku („pondělí 2. 11.“), bez času a pásma. */
    public static function day(LocalDate $date): string
    {
        $formatter = new IntlDateFormatter('cs_CZ', IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, 'EEEE d. M.');

        return (string) $formatter->format($date->utcMidnight());
    }

    /**
     * Datum číslem do věty („14. 9.“); rok jen když není ten, ve kterém je `$today`
     * („14. 9. 2025“).
     */
    public static function numericDate(LocalDate $date, LocalDate $today): string
    {
        return "{$date->day}. {$date->month}.".($date->year === $today->year ? '' : " {$date->year}");
    }

    /** Hodina s předložkou („v 8:00“, „ve 13:00“). */
    private static function atHour(CarbonImmutable $at, Timezone $timezone): string
    {
        $local = $at->setTimezone($timezone->name);

        return (in_array($local->hour, self::HOURS_WITH_VE, true) ? 've' : 'v').' '.$local->format('G:i');
    }

    private static function formatted(DateTimeImmutable $at, Timezone $timezone, string $pattern): string
    {
        $formatter = new IntlDateFormatter('cs_CZ', IntlDateFormatter::NONE, IntlDateFormatter::NONE, $timezone->name, null, $pattern);

        return (string) $formatter->format($at);
    }
}
