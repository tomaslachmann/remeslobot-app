<?php

namespace App\Domain\Assistant\ToolTimes;

use App\Support\Time\IsoTimeRange;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Hovor (#1020): vedle strojového údaje znění slovy ze {@see SpokenTime}, u času `spoken`, u pole `spoken_<pole>`. Mozek
 * hovoru ho opakuje a kontrola vět má v důkazu totéž.
 */
final readonly class SpokenToolTimes implements ToolTimes
{
    public function window(TimeRange $during, Timezone $timezone): array
    {
        return [...IsoTimeRange::toFieldsIn($during, $timezone), 'spoken' => SpokenTime::aloudBetween($during, $timezone)];
    }

    public function slot(TimeRange $during, Timezone $timezone): array
    {
        return [...IsoTimeRange::toFieldsIn($during, $timezone), 'spoken' => SpokenTime::aloud($during->start, $timezone)];
    }

    public function sentParts(array $parts, Timezone $timezone): array
    {
        return ['parts' => array_map(fn (TimeRange $part): array => $this->slot($part, $timezone), $parts)];
    }

    public function moment(string $field, CarbonImmutable $at, Timezone $timezone): array
    {
        return [$field => IsoTimeRange::instantIn($at, $timezone), "spoken_{$field}" => SpokenTime::aloud($at, $timezone)];
    }

    public function dayStart(string $field, CarbonImmutable $at, Timezone $timezone): array
    {
        return [$field => IsoTimeRange::instantIn($at, $timezone), "spoken_{$field}" => SpokenTime::aloudDay($timezone->localDate($at))];
    }

    public function day(string $field, LocalDate $date): array
    {
        return [$field => (string) $date, "spoken_{$field}" => SpokenTime::aloudDay($date)];
    }

    public function momentInText(CarbonImmutable $at, Timezone $timezone): string
    {
        return IsoTimeRange::instantIn($at, $timezone).' (slovy: '.SpokenTime::aloud($at, $timezone).')';
    }

    public function dayInText(LocalDate $date): string
    {
        return $date.' (slovy: '.SpokenTime::aloudDay($date).')';
    }
}
