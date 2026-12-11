<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Actor;

/**
 * Jediná definice „zákazníkovi teď je kudy napsat“ (#1599, #1602) pro karty se zprávou za řemeslníka: nabídku termínu
 * (`offer_appointment`), přesun (`reschedule_appointment`), kartu se zrušením termínu, zprávu z věty
 * (`draft_customer_message`), zrušení termínu bez zprávy, které bez kanálu zákazník stejně dostat nemůže, i zprávu, kterou
 * Bára zahajuje sama z myšlení (#1936, `TemplateDraft::reachableFocus()`).
 * Dosažitelnost je dosažitelnost člověka ({@see PersonContact::offer()}): člověk, který psal, kanálem své místnosti,
 * kdo ještě nenapsal, na zapsaný kontakt (#1926, zakladatel 11. 12. 2026: „vzdy poslat na kontakt to nedava smysl
 * jinak.“). Čte ve firmě volajícího (RLS).
 */
final readonly class ReachableRoom
{
    public function __construct(private PersonContact $contact) {}

    /** Jde člověku `$personId` teď napsat? */
    public function reaches(?string $personId): bool
    {
        return $personId !== null && $this->contact->offer($personId)->replyChannel !== null;
    }

    /**
     * Místnost, kudy člověku `$personId` teď napsat, jako předmět karty se zprávou; když ji ještě nemá, založí ji
     * pod klíčem `$idempotencyKey` ({@see PersonContact::room()}). `null`, když mu napsat nejde.
     */
    public function open(Actor $actor, ?string $personId, string $idempotencyKey): ?string
    {
        return $personId !== null && $this->reaches($personId) ? $this->contact->room($actor, $personId, $idempotencyKey) : null;
    }
}
