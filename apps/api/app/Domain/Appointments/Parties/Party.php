<?php

namespace App\Domain\Appointments\Parties;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\AppointmentsServiceProvider;
use App\Domain\Appointments\Booking\LostHolds;
use App\Domain\Appointments\Notices\ChangeNotices;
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
     * podle druhu a začátek až od nejdřívějšího začátku podle lhůty na potvrzení. Řemeslník určuje čas sám.
     */
    public function offersFromCalendar(): bool;

    /**
     * Rozhoduje aktér srážku s jiným čekajícím termínem pracovníka ({@see LostHolds::collidesIfAgreed()}),
     * když nabídne nebo potvrdí čas, který se s ním kryje? Řemeslník ano, srážku tím rozhodl sám.
     * Zákazník ano: jeho návrh čeká na řemeslníka a potvrzuje jen to, co mu nabídl řemeslník.
     * Parťák ne, ani s povolením oblasti: jeho návrh čeká na zákazníka a jeho potvrzení by čekající
     * termín jiného zákazníka (podržení i nabídku řemeslníka) odsunulo bez řemeslníka (review #348,
     * kolo 3, B1; zakladatel 3. 11. 2026, #352).
     */
    public function decidesCollisions(): bool;

    /**
     * Smí aktér jednat o termínech této zakázky?
     *
     * @throws ModelNotFoundException cizí zakázka (404)
     */
    public function authorize(Actor $actor, Job $job): void;

    /**
     * Je změna od tohoto aktéra zpráva pro řemeslníka (rozhodnutí zakladatele 4)? Složka myšlení u ní ukáže větu
     * a myšlení mu o ní řekne ({@see ChangeNotices}, #231). Řemeslník ví, co udělal sám, a parťák své kroky oznamuje
     * nástrojem, proto jejich kroky zprávou nejsou.
     */
    public function notifiesTradesman(): bool;
}
