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
 * (`AlternativeSlots`, #231); šablona sama kalendář nečte. Text nese jen začátky v pásmu firmy: délku
 * zákazník nedostane, stejně jako u potvrzení termínu, protože konec je jen odhad.
 *
 * Celé časy (i s koncem) zpráva nese v řádku ({@see self::recorded()}): přeověření před odesláním se ptá
 * kalendáře na tytéž časy, které zákazník čte, ne na nový výpočet (review #1349 L2).
 *
 * Dva časy jsou jedno tvrzení: šablona dostane od každého typu tvrzení nejvýš jedno. Tvrzení je
 * nese chronologicky (dřívější první), ať je text čte popořadě, a dva stejné začátky nepřijme.
 */
final readonly class AlternativeTimes implements TemplateClaim
{
    /** Druh tvrzení v řádku zprávy (`room_messages.claims`). */
    public const string KIND = 'alternative_times';

    private function __construct(
        public CarbonImmutable $first,
        public CarbonImmutable $second,
        private CarbonImmutable $firstEnd,
        private CarbonImmutable $secondEnd,
    ) {}

    /** @throws LogicException oba časy začínají stejně (nabídka dvou časů by byla jeden čas) */
    public static function in(Timezone $timezone, TimeRange $first, TimeRange $second): self
    {
        $a = $first->start->setTimezone($timezone->name);
        $b = $second->start->setTimezone($timezone->name);
        if ($a->equalTo($b)) {
            throw new LogicException('Tvrzení jiných časů dostalo dva stejné začátky.');
        }

        $aEnd = $first->end->setTimezone($timezone->name);
        $bEnd = $second->end->setTimezone($timezone->name);

        return $a < $b ? new self($a, $b, $aEnd, $bEnd) : new self($b, $a, $bEnd, $aEnd);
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

    /**
     * Tvrzení, jak ho nese řádek zprávy (čte ho `SlotsStillFreeRecheck`).
     *
     * @return array{kind: string, slots: list<array{start: string, end: string}>}
     */
    public function recorded(): array
    {
        return ['kind' => self::KIND, 'slots' => [
            ['start' => $this->first->toIso8601String(), 'end' => $this->firstEnd->toIso8601String()],
            ['start' => $this->second->toIso8601String(), 'end' => $this->secondEnd->toIso8601String()],
        ]];
    }
}
