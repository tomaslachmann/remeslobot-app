<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Strojové časy zůstávají i v hovoru. Model a kontrola vět dostanou vedle nich stejné znění.
 * TODO(#1019): při zavedení PhoneMode přesuň výběr podoby do modulu režimu.
 */
enum ToolTimes
{
    case Written;
    case Spoken;

    public static function for(AssistantMode $mode): self
    {
        return $mode === AssistantMode::Phone ? self::Spoken : self::Written;
    }

    /** @return array{starts_at: string, ends_at: string, spoken?: string} */
    public function window(TimeRange $during, Timezone $timezone): array
    {
        $fields = IsoTimeRange::toFieldsIn($during, $timezone);
        if ($this === self::Spoken) {
            $fields['spoken'] = SpokenTime::aloudBetween($during, $timezone);
        }

        return $fields;
    }

    /** @return array{starts_at: string, ends_at: string, spoken?: string} */
    public function slot(TimeRange $during, Timezone $timezone): array
    {
        $fields = IsoTimeRange::toFieldsIn($during, $timezone);
        if ($this === self::Spoken) {
            $fields['spoken'] = SpokenTime::aloud($during->start, $timezone);
        }

        return $fields;
    }

    /**
     * Z už načtených částí, bez dalšího dotazu na začátek termínu.
     *
     * @return array{id: string, state: string, parts: list<array{starts_at: string, ends_at: string, spoken?: string}>}
     */
    public function details(Appointment $appointment, Timezone $timezone): array
    {
        $facts = $appointment->facts($timezone);
        if ($this === self::Spoken) {
            foreach ($facts['parts'] as $index => $part) {
                $facts['parts'][$index]['spoken'] = SpokenTime::aloud(CarbonImmutable::parse($part['starts_at']), $timezone);
            }
        }

        return $facts;
    }

    /** @return array{starts_at?: string, spoken?: string} */
    public function appointment(CarbonImmutable $start, Timezone $timezone): array
    {
        return $this === self::Spoken ? [
            'starts_at' => IsoTimeRange::instantIn($start, $timezone),
            'spoken' => SpokenTime::aloud($start, $timezone),
        ] : [];
    }

    /** @return array<string, string> */
    public function deadline(string $field, CarbonImmutable $at, Timezone $timezone): array
    {
        $fields = [$field => IsoTimeRange::instantIn($at, $timezone)];
        if ($this === self::Spoken) {
            $fields['spoken_'.$field] = SpokenTime::aloud($at, $timezone);
        }

        return $fields;
    }

    /** @return array{spoken_from?: string, spoken_to?: string} */
    public function days(LocalDate $from, LocalDate $to): array
    {
        return $this === self::Spoken ? [
            'spoken_from' => SpokenTime::aloudDay($from),
            'spoken_to' => SpokenTime::aloudDay($to),
        ] : [];
    }
}
