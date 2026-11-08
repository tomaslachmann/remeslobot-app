<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubject;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\TurnOrigins;

/**
 * Parťák navrhl (CONTEXT: Návrh). Obsah návrhu v payloadu není (ADR 0040), čte se z `proposals`.
 *
 * Podnět je jen předání, které založil tah `customer` (#522): tah tím skončil a zákazník čeká na
 * řemeslníka. `room.message_received` to poznat nemůže, tah v tu chvíli ještě neběžel. Předání je
 * návrh pod klíčem předání tahu ({@see TurnKey::handoff()}, {@see TurnKey::lastResort()}); nad kým,
 * řekne modul subjektu ({@see ProposalSubject::cueSubject()}), u tahu `customer` je to místnost.
 * Předání z jiných režimů a ostatní návrhy podnět nezakládají. Režim tahu říká port
 * {@see TurnOrigins}, vyřešený až při čtení: typy událostí se sestavují s logem.
 */
final class ProposalRaised implements Cueing
{
    public function name(): string
    {
        return 'proposal.raised';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'proposal';
    }

    public function payload(): array
    {
        return [
            'subject_id' => Field::id(),
            'requires_signature' => Field::boolean(),
            'turn_id' => Field::id()->nullable(),
        ];
    }

    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        /** @var array{turn_id: string|null} $payload schéma typu události */
        $payload = $event->payload;
        $turnId = $payload['turn_id'];
        $proposal = $turnId === null ? null : Proposal::query()->find($event->aggregateId);
        if ($turnId === null || $proposal === null || ! in_array($proposal->idempotency_key, [TurnKey::handoff($turnId), TurnKey::lastResort($turnId)], true)) {
            return null;
        }

        return app(TurnOrigins::class)->fromCustomer($turnId)
            ? app(ProposalSubjects::class)->find($proposal->subject_type)?->cueSubject($proposal->subject_id)
            : null;
    }
}
