<?php

namespace App\Domain\Appointments\Parties;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\AppointmentsServiceProvider;
use App\Domain\Appointments\Booking\LostHolds;
use App\Domain\Appointments\Proposer;
use App\Domain\Appointments\Side;
use App\Domain\Jobs\Job;
use App\Support\Registry\Named;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Kdo s termínem jedná: modul pro každý druh aktéra (jméno = `ActorKind`), registrovaný pod
 * {@see AppointmentsServiceProvider::PARTIES}. Akce termínu se podle aktéra nevětví: co aktér
 * smí, říká jeho modul a stavový automat.
 */
interface Party extends Named
{
    /**
     * Strana dohody, za kterou aktér potvrzuje a mění (`null` = žádná, třeba systém nebo parťák bez
     * povolení oblasti). Modul ji smí odvodit z aktéra (parťák pod stropem brány s povolením, #344).
     */
    public function side(Actor $actor): ?Side;

    /** Jako kdo aktér navrhuje nový termín (`null` = nový termín založit nesmí). */
    public function proposer(): ?Proposer;

    /**
     * Vybírá jen z kalendáře (parťák, zákazník přes odkaz): volný čas podle kalendáře, délka
     * podle druhu a začátek až po lhůtě na potvrzení. Řemeslník určuje čas sám.
     */
    public function offersFromCalendar(): bool;

    /**
     * Smí aktér navrhnout čas, jehož domluva by uvolnila čekající podržení jiného zákazníka
     * ({@see LostHolds::ifAgreed()})? Řemeslník ano, srážku tím rozhodl sám. Zákazník ano, jeho
     * návrh čeká na řemeslníka a ten srážku rozhodne potvrzením. Parťák ne: jeho návrh čeká na
     * zákazníka, jehož potvrzení by podržení jiného zákazníka tiše uvolnilo (review #348, kolo 3).
     */
    public function offersOverHolds(): bool;

    /**
     * Smí aktér jednat o termínech této zakázky?
     *
     * @throws ModelNotFoundException cizí zakázka (404)
     */
    public function authorize(Actor $actor, Job $job): void;

    /** Dostane řemeslník o změně od tohoto aktéra oznámení, když ho událost má (push, rozhodnutí zakladatele 4)? */
    public function notifiesTradesman(): bool;
}
