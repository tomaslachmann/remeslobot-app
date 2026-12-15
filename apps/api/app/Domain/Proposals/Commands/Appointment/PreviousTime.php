<?php

namespace App\Domain\Proposals\Commands\Appointment;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;

/**
 * Čas termínu, kterého se krok řetězu týká (#1978): původní čas přesouvaného termínu a čas rušeného. Jediná definice pro
 * `propose_appointment_time` i `cancel_for_tradesman`: nepovinné pole `previous_parts` ve vstupu kroku, jen pro kartu
 * (akce ho nečte), ve stejném tvaru jako `parts` (ISO 8601 s posunem pásma firmy, {@see IsoTimeRange::toFieldsIn()}).
 */
final class PreviousTime
{
    public const string FIELD = 'previous_parts';

    /**
     * Části času termínu pro vstup kroku.
     *
     * @return list<array{starts_at: string, ends_at: string}>
     */
    public static function of(Appointment $appointment, Timezone $timezone): array
    {
        return array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), $appointment->parts());
    }

    /**
     * Vstup kroku s časem termínu, když ho krok nese.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function with(array $input, Appointment $appointment, Timezone $timezone): array
    {
        return [...$input, self::FIELD => self::of($appointment, $timezone)];
    }

    /**
     * Neplatný čas termínu odmítne; chybějící pole je v pořádku.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection
     */
    public static function validate(array $input): void
    {
        if (array_key_exists(self::FIELD, $input) && IsoTimeRange::listFromFields($input[self::FIELD]) === null) {
            throw new Rejection('invalid_payload', 'Části času termínu potřebují začátek a konec v ISO 8601 s posunem.');
        }
    }
}
