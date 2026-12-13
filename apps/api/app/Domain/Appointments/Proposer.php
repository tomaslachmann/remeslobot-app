<?php

namespace App\Domain\Appointments;

use App\Domain\Actions\Actor;

/**
 * Kdo čas termínu navrhl (`appointments.proposed_by`). Návrh se počítá jako potvrzení strany,
 * za kterou navrhující mluví, takže termín pak čeká na druhou stranu (datový model §9.1).
 */
enum Proposer: string
{
    case Customer = 'customer';
    case Assistant = 'assistant';
    case Tradesman = 'tradesman';

    /**
     * Strana, za kterou navrhující zakládá nový termín (podržení, nabídka): parťák drží čas za
     * zákazníka. Nový čas existujícího termínu, čekajícího i přesun domluveného, dostane stav
     * z přechodu automatu, ne odsud (parťák s povolením oblasti navrhuje i za řemeslníka, přesun
     * pak čeká na zákazníka); `proposed_by` pak jen říká, kdo čas navrhl.
     */
    public function side(): Side
    {
        return match ($this) {
            self::Customer, self::Assistant => Side::Customer,
            self::Tradesman => Side::Tradesman,
        };
    }

    /**
     * Kdo čas, který aktér `$actor` navrhuje jako `$this`, skutečně vybral (#1615): pod stropem brány s povolením oblasti
     * ({@see Actor::actsWithGrant()}) ho vybral parťák a nikdo ho po něm neschválil, i když jako parťák za uživatele
     * mluví za stranu řemeslníka; zapíše se proto jako vybraný parťákem. Strana, za kterou se čas navrhuje (a stav
     * nového termínu), zůstává z modulu strany; tohle mění jen zapsaný původ.
     */
    public function chosenBy(Actor $actor): self
    {
        return $actor->actsWithGrant() ? self::Assistant : $this;
    }
}
