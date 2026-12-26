<?php

namespace App\Domain\Assistant\ToolTimes;

use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Podoba časů ve výsledku nástroje pro model. Strojový údaj v pásmu firmy nese každá podoba; co k němu patří navíc
 * (v hovoru znění slovy), ví jen ona. Vybírá ji režim tahu.
 */
interface ToolTimes
{
    /**
     * Volno od–do, ve kterém se čas teprve vybere.
     *
     * @return array{starts_at: string, ends_at: string, spoken?: string}
     */
    public function window(TimeRange $during, Timezone $timezone): array;

    /**
     * Termín, jeho část nebo nabízený čas: zákazníkovi se říká jen začátek.
     *
     * @return array{starts_at: string, ends_at: string, spoken?: string}
     */
    public function slot(TimeRange $during, Timezone $timezone): array;

    /**
     * Části termínu, které model sám poslal ve volání: pole výsledku, jen když k nim podoba má co dodat.
     *
     * @param  list<TimeRange>  $parts
     * @return array{parts?: list<array{starts_at: string, ends_at: string, spoken?: string}>}
     */
    public function sentParts(array $parts, Timezone $timezone): array;

    /** @return array<string, string> okamžik v poli `$field` */
    public function moment(string $field, CarbonImmutable $at, Timezone $timezone): array;

    /** @return array<string, string> začátek dne v poli `$field`; hranice, ne čas, který by se říkal */
    public function dayStart(string $field, CarbonImmutable $at, Timezone $timezone): array;

    /** @return array<string, string> den v poli `$field` */
    public function day(string $field, LocalDate $date): array;

    /** Okamžik uvnitř věty pro model. */
    public function momentInText(CarbonImmutable $at, Timezone $timezone): string;

    /** Den uvnitř věty pro model. */
    public function dayInText(LocalDate $date): string;
}
