<?php

namespace App\Domain\Assistant\Tools\ProposeRoomAssignment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Events\RoomAssigned;

/**
 * Místnost dostala člověka (#477): otevřená karta návrhu přiřazení z {@see ProposeRoomAssignmentTool} ztratila smysl
 * a Bára ji stáhne, ať řemeslník nevidí starý návrh vedle hotového přiřazení a po vrácení přiřazení neblokuje nový.
 * Stahuje se i karta s nabídkou zrušení, stejně jako při vrácení přiřazení (`RoomUnassignmentSettlement`).
 *
 * Přiřazení schválením karty se tu nic nestahuje: schválená karta už otevřená není. Konzument logu: stažení má
 * klíč události a karty, opakování nic nezdvojí; souběh s ťuknutím rozhodne podmíněný zápis akce stažení.
 */
final readonly class WithdrawAssignedRoomCards implements Consumer
{
    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return 'assistant.withdraw_assigned_room_cards';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(RoomAssigned::class)) {
            return;
        }
        $cards = AssignmentCards::of(new SubjectRef(RoomSubject::NAME, $event->aggregateId), ProposalStatus::open())->orderBy('id')->get();
        foreach ($cards as $card) {
            $this->actions->run(Actor::assistant($event->companyId), new WithdrawProposal($card->id, anyOpen: true), "room.assigned:{$event->id}:withdraw:{$card->id}");
        }
    }
}
