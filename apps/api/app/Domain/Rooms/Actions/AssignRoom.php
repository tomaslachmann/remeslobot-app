<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\People\Person;
use App\Domain\Rooms\Events\RoomAssigned;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\MoveMessages;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomTimeline;

/** Přiřadí místnost bez člověka existujícímu člověku. */
final readonly class AssignRoom implements Action, AlwaysConfirm, ConcernsCustomer, CustomerNever
{
    public function __construct(public string $roomId, public string $personId) {}

    public function customerId(): string
    {
        return AggregateLookup::find(Person::class, $this->personId)->id;
    }

    public function handle(ActionContext $context): array
    {
        $source = AggregateLookup::find(Room::class, $this->roomId);
        $person = AggregateLookup::find(Person::class, $this->personId);
        // HeldMessages drží výhradní zámek nastavení a pak zamyká více místností.
        // Stejné pořadí brání cyklu při souběžném přiřazení a uvolnění zpráv.
        OutboundSettingsLock::shared($context);
        RoomRecords::lock($context, $source);
        $source->refresh();
        if ($source->person_id !== null || $source->assigned_room_id !== null) {
            throw new Rejection('room_already_assigned', 'Tato místnost už má přiřazeného člověka.');
        }

        $target = RoomRecords::forPerson($context, $person->id);
        $summary = app(RoomTimeline::class)->assignmentSummary($source->id);
        MoveMessages::between($context, $source, $target);
        $source->update(['assigned_room_id' => $target->id, 'assigned_at' => app(RoomTimeline::class)->clock()->format('Y-m-d H:i:s.uP')]);
        $context->record(RoomAssigned::class, $source->id, ['target_room_id' => $target->id, 'person_id' => $target->person_id]);

        return ['room_id' => $target->id, 'person_id' => $target->person_id, 'moved_count' => $summary['moved_count'], 'unanswered_ids' => $summary['unanswered_ids']];
    }
}
