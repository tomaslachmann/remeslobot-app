<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Rooms\RoomRedirect;

/**
 * Parťák navrhl (CONTEXT: Návrh). Obsah návrhu v payloadu není (ADR 0040), čte se z `proposals`.
 *
 * Podnět je jen předání nad místností, které založil tah `customer` (#522): tah tím skončil
 * a zákazník čeká na řemeslníka. `room.message_received` to poznat nemůže, tah v tu chvíli ještě
 * neběžel. Předání z jiných režimů a ostatní návrhy podnět nezakládají. Režim tahu říká port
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
        if ($turnId === null || $proposal === null || ! self::roomHandoff($proposal)) {
            return null;
        }
        $room = RoomRedirect::find($proposal->subject_id);

        return $room !== null && app(TurnOrigins::class)->fromCustomer($turnId) ? CueSubject::room($room->id) : null;
    }

    /** Otázka s předáním (CONTEXT: Předání) nad místností. */
    private static function roomHandoff(Proposal $proposal): bool
    {
        return $proposal->type === QuestionType::NAME && $proposal->subject_type === RoomSubject::NAME
            && ($proposal->payload['kind'] ?? null) === HandoffContent::NAME;
    }
}
