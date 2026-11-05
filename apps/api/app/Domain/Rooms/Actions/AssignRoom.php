<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\People\Person;
use App\Domain\Rooms\Events\RoomAssigned;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\MoveMessages;
use App\Domain\Rooms\Room;

/** Přiřadí místnost bez člověka existujícímu člověku. */
final readonly class AssignRoom implements Action, CustomerNever, FreeForUser
{
    public function __construct(public string $roomId, public string $personId) {}

    public function handle(ActionContext $context): array
    {
        $source = AggregateLookup::find(Room::class, $this->roomId);
        AggregateLookup::find(Person::class, $this->personId);
        RoomRecords::lock($context, $source);
        $source->refresh();
        if ($source->person_id !== null || $source->assigned_room_id !== null) {
            throw new Rejection('room_already_assigned', 'Tato místnost už má přiřazeného člověka.');
        }

        $target = RoomRecords::forPerson($context, $this->personId);
        MoveMessages::between($source, $target);
        $source->update(['assigned_room_id' => $target->id]);
        $context->record(RoomAssigned::class, $source->id, ['target_room_id' => $target->id, 'person_id' => $target->person_id]);

        return ['room_id' => $target->id, 'person_id' => $target->person_id];
    }
}
