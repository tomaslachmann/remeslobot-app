<?php

namespace App\Domain\Calendar;

use App\Domain\Actions\Rejection;
use App\Support\Time\Timezone;
use App\Support\Time\WorkingHours;
use InvalidArgumentException;

/**
 * Týden pracovní doby ve tvaru, v jakém ho řeknou řemeslník a model a v jakém ho drží karta: ISO den
 * (1 = pondělí) → úseky `[od, do]`; den bez úseků v týdnu není. Platnost úseků (tvar času, od před do, bez překryvu)
 * ověřuje {@see WorkingHours}, takže se pravidla nezdvojují. Čte se i ukazuje lidsky ({@see self::text()}).
 */
final readonly class WorkingWeek
{
    /** Zkratka dne a jeho jméno v textech pro řemeslníka. */
    private const array DAYS = [1 => 'po', 2 => 'út', 3 => 'st', 4 => 'čt', 5 => 'pá', 6 => 'so', 7 => 'ne'];

    /** @param array<int, list<array{string, string}>> $days */
    private function __construct(private array $days) {}

    /**
     * @param  array<mixed>  $week  ISO den → úseky; prázdné dny se zahodí
     *
     * @throws InvalidCalendarSettings týden není platný
     */
    public static function of(Timezone $timezone, array $week): self
    {
        try {
            $valid = WorkingHours::fromArray($timezone, $week)->toArray();
        } catch (InvalidArgumentException) {
            throw InvalidCalendarSettings::workingHours();
        }

        return new self(array_filter($valid, fn (array $ranges) => $ranges !== []));
    }

    /**
     * Týden ze vstupu karty (`expected_version` a `working_hours`), který ukládají příkazy pracovní doby: verze je kladné
     * číslo, nebo `null` pro první nastavení.
     *
     * @param  array<mixed>  $input
     *
     * @throws Rejection vstup nemá platný tvar
     * @throws InvalidCalendarSettings týden není platný
     */
    public static function ofCard(Timezone $timezone, array $input): self
    {
        $version = $input['expected_version'] ?? null;
        if ($version !== null && (! is_int($version) || $version < 1)) {
            throw new Rejection('invalid_payload', 'Pole expected_version musí být verze, nebo null.');
        }
        $week = $input['working_hours'] ?? null;

        return self::of($timezone, is_array($week) ? $week : throw new Rejection('invalid_payload', 'Pole working_hours musí být týden.'));
    }

    /**
     * Týden s přepsanými dny: den z `$changes` nahradí celý den (prázdný seznam úseků ho zruší), ostatní zůstanou.
     *
     * @param  array<int, array<mixed>>  $changes  ISO den → úseky
     *
     * @throws InvalidCalendarSettings
     */
    public function with(Timezone $timezone, array $changes): self
    {
        return self::of($timezone, $changes + $this->days);
    }

    public function isEmpty(): bool
    {
        return $this->days === [];
    }

    /** @return array<int, list<array{string, string}>> */
    public function toArray(): array
    {
        return $this->days;
    }

    /** „po–čt 7:00–17:00, pá 7:00–12:00“; „nic“ pro týden bez dne. Po sobě jdoucí dny se stejnou dobou se spojí. */
    public function text(): string
    {
        $groups = [];
        foreach ($this->days as $day => $ranges) {
            $time = implode(' a ', array_map(fn (array $range) => self::clock($range[0]).'–'.self::clock($range[1]), $ranges));
            $last = array_key_last($groups);
            if ($last !== null && $groups[$last]['time'] === $time && $groups[$last]['to'] === $day - 1) {
                $groups[$last]['to'] = $day;
            } else {
                $groups[] = ['from' => $day, 'to' => $day, 'time' => $time];
            }
        }

        return $groups === [] ? 'nic' : implode(', ', array_map(
            fn (array $group) => ($group['from'] === $group['to'] ? self::DAYS[$group['from']] : self::DAYS[$group['from']].'–'.self::DAYS[$group['to']]).' '.$group['time'],
            $groups,
        ));
    }

    /** Čas bez nuly navíc: 07:00 → 7:00. */
    private static function clock(string $time): string
    {
        return (int) substr($time, 0, 2).substr($time, 2);
    }
}
