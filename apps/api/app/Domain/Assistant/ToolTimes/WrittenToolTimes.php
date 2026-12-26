<?php

namespace App\Domain\Assistant\ToolTimes;

use App\Support\Time\IsoTimeRange;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/** Psaný rozhovor: jen strojový údaj, větu s časem doplní kód z tvrzení odpovědi. */
final readonly class WrittenToolTimes implements ToolTimes
{
    public function window(TimeRange $during, Timezone $timezone): array
    {
        return IsoTimeRange::toFieldsIn($during, $timezone);
    }

    public function slot(TimeRange $during, Timezone $timezone): array
    {
        return IsoTimeRange::toFieldsIn($during, $timezone);
    }

    public function sentParts(array $parts, Timezone $timezone): array
    {
        return [];
    }

    public function moment(string $field, CarbonImmutable $at, Timezone $timezone): array
    {
        return [$field => $this->momentInText($at, $timezone)];
    }

    public function dayStart(string $field, CarbonImmutable $at, Timezone $timezone): array
    {
        return $this->moment($field, $at, $timezone);
    }

    public function day(string $field, LocalDate $date): array
    {
        return [$field => (string) $date];
    }

    public function momentInText(CarbonImmutable $at, Timezone $timezone): string
    {
        return IsoTimeRange::instantIn($at, $timezone);
    }

    public function dayInText(LocalDate $date): string
    {
        return (string) $date;
    }
}
