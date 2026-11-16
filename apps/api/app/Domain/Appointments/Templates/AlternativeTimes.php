<?php

namespace App\Domain\Appointments\Templates;

use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Tvrzení `slot` šablon termínů (CONTEXT: Tvrzení, #230): dva jiné volné časy, které parťák nabízí
 * místo termínu, který nevyšel. Skládá ho ten, kdo šablonu posílá, z časů ověřených kalendářem
 * (`AlternativeSlots`, #231); šablona sama kalendář nečte. Nese jen začátky v pásmu firmy: délku
 * zákazník nedostane, stejně jako u potvrzení termínu, protože konec je jen odhad.
 *
 * Dva časy jsou jedno tvrzení: šablona dostane od každého typu tvrzení nejvýš jedno.
 */
final readonly class AlternativeTimes implements TemplateClaim
{
    private function __construct(
        public CarbonImmutable $first,
        public CarbonImmutable $second,
    ) {}

    public static function in(Timezone $timezone, TimeRange $first, TimeRange $second): self
    {
        return new self($first->start->setTimezone($timezone->name), $second->start->setTimezone($timezone->name));
    }

    /** Pásmo firmy, ve kterém tvrzení časy nese. */
    public function timezone(): Timezone
    {
        return Timezone::fromStored($this->first->getTimezone()->getName());
    }

    /** Do kdy nabídka dává smysl: začátek dřívějšího z obou časů. */
    public function earliest(): CarbonImmutable
    {
        return $this->first->min($this->second);
    }
}
