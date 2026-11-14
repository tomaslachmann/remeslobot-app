<?php

namespace App\Domain\Appointments\Parties\Assistant;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Limits\AssistantNeverConfirms\AssistantNeverConfirms;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Appointments\Proposer;
use App\Domain\Appointments\Side;
use App\Domain\Jobs\Job;

/**
 * Parťák, který nejedná za uživatele (rozhovor se zákazníkem): podrží čas za zákazníka (termín
 * čeká na řemeslníka), jen z kalendáře. Bez povolení oblasti za žádnou stranu nepotvrzuje ani
 * nemění. S povolením oblasti v rozsahu zákazníka (strop brány, {@see Actor::actsWithGrant()})
 * jedná za stranu řemeslníka: potvrdí, podržení je rovnou domluvené, navrhne jiný čas (ne přes
 * jiný čekající termín, {@see self::decidesCollisions()}), odmítne,
 * uvolní, zruší i prodlouží lhůtu (zakladatel 3. 11. 2026: „Potvrdit i držet čas na práci“, k PR
 * #348 „Rovnou domluvený“ a „proste idealni asistent“; odmítnutí, uvolnění, zrušení a prodloužení
 * moje rozhodnutí (manažer) podle „nesmíme asistentovi uříznout ruce“). Řemeslník o každém
 * kroku dostane zprávu z brány (proveď a oznam). Typ akce i zákazníka ověřil `Actions::run` proti
 * stropu. Parťák za uživatele jedná jako řemeslník ({@see Parties::of()}).
 */
final readonly class AssistantParty implements Party
{
    public function name(): string
    {
        return ActorKind::Assistant->value;
    }

    /**
     * Jediný bod hranice „parťák bez povolení oblasti termín nedomluví“ (#753): bez strany ho
     * pevná hranice {@see AssistantNeverConfirms} nepustí k potvrzení a {@see Lifecycle::requireConfirmingSide()}
     * k žádnému přechodu do domluveného, ani z podržení.
     */
    public function side(Actor $actor): ?Side
    {
        return $actor->actsWithGrant() ? Side::Tradesman : null;
    }

    public function proposer(): Proposer
    {
        return Proposer::Assistant;
    }

    public function offersFromCalendar(): bool
    {
        return true;
    }

    /**
     * Ani s povolením oblasti: srážku dvou zákazníků parťák nerozhodne sám, navrhne řešení
     * řemeslníkovi (zakladatel 3. 11. 2026, #352).
     */
    public function decidesCollisions(): bool
    {
        return false;
    }

    public function authorize(Actor $actor, Job $job): void {}

    public function notifiesTradesman(): bool
    {
        return false;
    }
}
