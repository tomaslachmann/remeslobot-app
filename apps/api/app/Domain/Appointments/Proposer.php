<?php

namespace App\Domain\Appointments;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Actions\AcceptOfferedTime;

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
     *
     * Pojistka pro budoucí cestu: dnes ji v produkci nikdo nepoužije. Parťák za uživatele termín s povolením nepodrží
     * ani nenavrhne (`create_appointment` je jen v režimu zákazník a telefon, karty termínů z režimu řemeslník provede
     * řemeslník pod stropem schváleného příkazu bez povolení); parťák v rozhovoru se zákazníkem se zapisuje jako
     * `assistant` už ze své strany.
     */
    public function chosenBy(Actor $actor): self
    {
        return $actor->actsWithGrant() ? self::Assistant : $this;
    }

    /**
     * Smí parťák `$actor` za zákazníka potvrdit čas s tímhle původem na jeho „ano“ v rozhovoru ({@see AcceptOfferedTime})?
     * Čas, který řemeslník sám schválil, vždy (#1083). Čas, který vybral parťák, jen dokud má pod stropem brány povolení
     * oblasti ({@see Actor::actsWithGrant()}): samostatnost je dohoda, kterou řemeslník může zakázat (zakladatel
     * 5. 12. 2026: „kazda akce je i autoriazce dohoda. tzn muze to uziovatel zakazat“). Čas, který navrhl zákazník, ne.
     */
    public function confirmableForCustomerBy(Actor $actor): bool
    {
        return $this === self::Tradesman || ($this === self::Assistant && $actor->actsWithGrant());
    }
}
