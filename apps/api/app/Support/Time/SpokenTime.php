<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use IntlDateFormatter;

/**
 * Okamžik česky pro text člověku, v pásmu firmy („úterý 10. 11. v 10:00“: den ICU, hodina s předložkou), den bez času
 * („pondělí 2. 11.“): jediné místo těch formátů pro šablony zpráv i zprávy řemeslníkovi. Do věty
 * s předložkou, jak ho řekne člověk, jdou {@see on()} a {@see onDay()}.
 */
final class SpokenTime
{
    private const array ORDINAL = [
        1 => 'prvního', 'druhého', 'třetího', 'čtvrtého', 'pátého', 'šestého', 'sedmého', 'osmého', 'devátého', 'desátého',
        'jedenáctého', 'dvanáctého', 'třináctého', 'čtrnáctého', 'patnáctého', 'šestnáctého', 'sedmnáctého', 'osmnáctého',
        'devatenáctého', 'dvacátého', 'dvacátého prvního', 'dvacátého druhého', 'dvacátého třetího', 'dvacátého čtvrtého',
        'dvacátého pátého', 'dvacátého šestého', 'dvacátého sedmého', 'dvacátého osmého', 'dvacátého devátého',
        'třicátého', 'třicátého prvního',
    ];

    /** Číslovky pro hodiny a minuty, po „v“ a po „od/do“; složené se skládají z desítky a jednotky ({@see counted()}). */
    private const array AT = [
        1 => 'jednu', 'dvě', 'tři', 'čtyři', 'pět', 'šest', 'sedm', 'osm', 'devět', 'deset',
        'jedenáct', 'dvanáct', 'třináct', 'čtrnáct', 'patnáct', 'šestnáct', 'sedmnáct', 'osmnáct', 'devatenáct',
        20 => 'dvacet', 30 => 'třicet', 40 => 'čtyřicet', 50 => 'padesát',
    ];

    private const array FROM = [
        1 => 'jedné', 'dvou', 'tří', 'čtyř', 'pěti', 'šesti', 'sedmi', 'osmi', 'devíti', 'deseti',
        'jedenácti', 'dvanácti', 'třinácti', 'čtrnácti', 'patnácti', 'šestnácti', 'sedmnácti', 'osmnácti', 'devatenácti',
        20 => 'dvaceti', 30 => 'třiceti', 40 => 'čtyřiceti', 50 => 'padesáti',
    ];

    /** Tvary počítaného slova: „jednu hodinu“, „dvě hodiny“ i „od jedné hodiny“, „pět hodin“. */
    private const array HOUR = ['hodinu', 'hodiny', 'hodin'];

    private const array MINUTE = ['minutu', 'minuty', 'minut'];

    /** Den v týdnu s předložkou podle ISO čísla dne. */
    private const array ON_WEEKDAY = [1 => 'v pondělí', 2 => 'v úterý', 3 => 've středu', 4 => 've čtvrtek', 5 => 'v pátek', 6 => 'v sobotu', 7 => 'v neděli'];

    /** Do které hodiny je „ráno“. */
    private const int EARLY_UNTIL = 10;

    /** Hodiny, před kterými se říká „ve“ („ve dvě“, „ve čtrnáct“, „ve dvacet“). */
    private const array HOURS_WITH_VE = [2, 3, 4, 12, 13, 14, 20, 21, 22, 23];

    /** Den s datem a hodina s předložkou, jak ji řekne člověk („úterý 10. 11. v 10:00“, „středa 11. 11. ve 12:00“). */
    public static function of(CarbonImmutable $at, Timezone $timezone): string
    {
        return self::formatted($at->toDateTimeImmutable(), $timezone, 'EEEE d. M.').' '.self::atHour($at, $timezone);
    }

    /** Den pro hlas, bez číslic („ve čtvrtek devatenáctého listopadu“, #1020). */
    public static function aloudDay(LocalDate $date): string
    {
        return self::ON_WEEKDAY[$date->dayOfWeek()].' '.self::ORDINAL[$date->day].' '.self::formattedDay($date, 'MMMM');
    }

    /**
     * Okamžik pro hlas („ve čtvrtek devatenáctého listopadu ve čtrnáct hodin“). Po půlnoci se hodina neříká a předložka
     * taky ne; samotné „o půlnoci“ by zákazník pochopil jako konec toho dne.
     */
    public static function aloud(CarbonImmutable $at, Timezone $timezone): string
    {
        $local = $at->setTimezone($timezone->name);
        $clock = match (true) {
            $local->hour > 0 => self::preposition($local->hour).' '.self::clock($local, false),
            $local->minute > 0 => self::clock($local, false),
            default => 'hned po půlnoci',
        };

        return self::aloudDay($timezone->localDate($at)).' '.$clock;
    }

    /**
     * Okno pro hlas („… od osmi hodin do šestnácti hodin“). Den konce se říká, jen když okno sahá do dalšího dne;
     * půlnoc na konci patří ke dni, který jí končí.
     */
    public static function aloudBetween(TimeRange $during, Timezone $timezone): string
    {
        $firstDay = self::aloudDay($timezone->localDate($during->start));
        $lastDay = self::aloudDay($timezone->localDate($during->end->subSecond()));

        return $firstDay.' od '.self::clock($during->start->setTimezone($timezone->name), true)
            .' do '.self::clock($during->end->setTimezone($timezone->name), true).($lastDay === $firstDay ? '' : ' '.$lastDay);
    }

    /** Hodiny a minuty slovy, po „v“, nebo (`$range`) po „od/do“; v první hodině dne minuty po půlnoci. */
    private static function clock(CarbonImmutable $local, bool $range): string
    {
        $minutes = $local->minute === 0 ? null : self::counted($local->minute, self::MINUTE, $range);
        if ($local->hour === 0) {
            return $minutes === null ? 'půlnoci' : $minutes.' po půlnoci';
        }

        return self::counted($local->hour, self::HOUR, $range).($minutes === null ? '' : ' a '.$minutes);
    }

    /**
     * Číslovka s počítaným slovem ve 4. pádě („dvacet dvě hodiny“), nebo (`$range`) ve 2. pádě („dvaceti dvou hodin“).
     * Tvar slova u složené číslovky řídí její poslední číslice, jen po „dvacet jedna“ je množné „hodin“.
     *
     * @param  array{string, string, string}  $noun
     */
    private static function counted(int $value, array $noun, bool $range): string
    {
        $words = $range ? self::FROM : self::AT;
        $unit = isset($words[$value]) ? $value : $value % 10;
        $number = $unit === $value ? $words[$value] : $words[$value - $unit].' '.($unit === 1 && ! $range ? 'jedna' : $words[$unit]);
        $form = match (true) {
            $range => $unit === 1 ? 1 : 2,
            $value === 1 => 0,
            default => in_array($unit, [2, 3, 4], true) ? 1 : 2,
        };

        return $number.' '.$noun[$form];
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
     * Blízký okamžik `$at` tak, jak ho řekne tlačítko v `$now`: „ráno v 8:00“ (za noci nebo téhož dne brzy ráno), „zítra
     * v 8:00“, „v pondělí v 8:00“. „dnes ve 14:00“ a datum u dne za týden a dál jsou návrh znění, schvaluje zakladatel.
     */
    public static function soon(CarbonImmutable $at, CarbonImmutable $now, Timezone $timezone, bool $night): string
    {
        $day = $timezone->localDate($at);
        $days = intdiv($day->utcMidnight() - $timezone->localDate($now)->utcMidnight(), 86400);
        $early = $at->setTimezone($timezone->name)->hour < self::EARLY_UNTIL;

        return match (true) {
            $early && ($days === 0 || ($days === 1 && $night)) => 'ráno',
            $days === 0 => 'dnes',
            $days === 1 => 'zítra',
            $days < 7 => self::ON_WEEKDAY[$day->dayOfWeek()],
            default => self::onDay($day),
        }.' '.self::atHour($at, $timezone);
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

    /**
     * Okno tak, jak je napsané v časech s posunem pásma („čtvrtek 12. 11. od 9:00 do 10:00“): pro text, který zná jen
     * časy z obsahu karty a pásmo firmy nemá po ruce. Přes půlnoc říká i den konce.
     */
    public static function written(CarbonImmutable $start, CarbonImmutable $end): string
    {
        $endDay = $start->format('Y-m-d') === $end->format('Y-m-d') ? '' : self::localDay($end).' ';

        return self::localDay($start).' od '.$start->format('G:i').' do '.$endDay.$end->format('G:i');
    }

    /** Den do věty s předložkou („v pátek 13. listopadu“); měsíc slovem, aby věta mohla pokračovat i skončit. */
    public static function onDay(LocalDate $date): string
    {
        return self::ON_WEEKDAY[$date->dayOfWeek()].' '.self::date($date);
    }

    /** Den s měsícem slovem („5. prosince“), bez dne v týdnu: za předložku, kterou dává věta („do 5. prosince“). */
    public static function date(LocalDate $date): string
    {
        return self::formattedDay($date, 'd. MMMM');
    }

    /** Kalendářní den česky pro text člověku („pondělí 2. 11.“), bez času a pásma. */
    public static function day(LocalDate $date): string
    {
        return self::formattedDay($date, 'EEEE d. M.');
    }

    /** Hodina s předložkou („v 8:00“, „ve 13:00“). */
    private static function atHour(CarbonImmutable $at, Timezone $timezone): string
    {
        $local = $at->setTimezone($timezone->name);

        return self::preposition($local->hour).' '.$local->format('G:i');
    }

    private static function preposition(int $hour): string
    {
        return in_array($hour, self::HOURS_WITH_VE, true) ? 've' : 'v';
    }

    /** Den, jak ho okamžik nese (podle jeho posunu, ne podle pásma firmy). */
    private static function localDay(CarbonImmutable $at): string
    {
        return self::day(LocalDate::fromString($at->format('Y-m-d')));
    }

    private static function formattedDay(LocalDate $date, string $pattern): string
    {
        $formatter = new IntlDateFormatter('cs_CZ', IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, $pattern);

        return (string) $formatter->format($date->utcMidnight());
    }

    private static function formatted(DateTimeImmutable $at, Timezone $timezone, string $pattern): string
    {
        $formatter = new IntlDateFormatter('cs_CZ', IntlDateFormatter::NONE, IntlDateFormatter::NONE, $timezone->name, null, $pattern);

        return (string) $formatter->format($at);
    }
}
