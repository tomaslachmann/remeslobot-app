<?php

namespace App\Domain\Appointments\Templates;

use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Tvrzení `slot` šablon termínů (CONTEXT: Tvrzení, #230): dva jiné volné časy, které parťák nabízí
 * místo termínu, který nevyšel. Skládá ho ten, kdo šablonu posílá, z časů ověřených kalendářem
 * (`AlternativeSlots`, #231); šablona sama kalendář nečte. Nese jen začátky v pásmu firmy: délku
 * zákazník nedostane, stejně jako u potvrzení termínu, protože konec je jen odhad.
 *
 * Dva časy jsou jedno tvrzení: šablona dostane od každého typu tvrzení nejvýš jedno. Tvrzení je
 * nese chronologicky (dřívější první), ať je text čte popořadě, a dva stejné začátky nepřijme.
 */
final readonly class AlternativeTimes implements TemplateClaim
{
    private function __construct(
        public CarbonImmutable $first,
        public CarbonImmutable $second,
    ) {}

    /** @throws LogicException oba časy začínají stejně (nabídka dvou časů by byla jeden čas) */
    public static function in(Timezone $timezone, TimeRange $first, TimeRange $second): self
    {
        $a = $first->start->setTimezone($timezone->name);
        $b = $second->start->setTimezone($timezone->name);
        if ($a->equalTo($b)) {
            throw new LogicException('Tvrzení jiných časů dostalo dva stejné začátky.');
        }

        return $a < $b ? new self($a, $b) : new self($b, $a);
    }

    /** Pásmo firmy, ve kterém tvrzení časy nese. */
    public function timezone(): Timezone
    {
        return Timezone::fromStored($this->first->getTimezone()->getName());
    }

    /** Do kdy nabídka dává smysl: začátek dřívějšího z obou časů. */
    public function earliest(): CarbonImmutable
    {
        return $this->first;
    }
}
