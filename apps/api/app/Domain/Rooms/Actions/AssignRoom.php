<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\PersonCustomer;
use App\Domain\Rooms\Events\RoomAssigned;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\MoveMessages;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomTimeline;

/**
 * Přiřadí místnost bez člověka existujícímu člověku. Sloučenému ne: odmítne to stráž `person_merged`
 * s výsledným člověkem (#1113), jinak by místnost dostal člověk, který je jen přesměrování.
 */
final readonly class AssignRoom implements Action, AlwaysConfirm, ConcernsCustomer, CustomerNever
{
    /** Kód, podle kterého aplikace jedná; kontrakt ho vypíše ve výčtu `RejectionCode` (#1979). */
    public const string ALREADY_ASSIGNED = 'room_already_assigned';

    public function __construct(public string $roomId, public string $personId) {}

    /** Místnost už člověka má: odmítne přiřazení i založení člověka pro místnost. */
    public static function alreadyAssigned(): Rejection
    {
        return new Rejection(self::ALREADY_ASSIGNED, 'Tato místnost už má přiřazeného člověka.');
    }

    public function customerId(): string
    {
        return PersonCustomer::of($this->personId);
    }

    public function handle(ActionContext $context): array
    {
        $source = AggregateLookup::find(Room::class, $this->roomId);
        // HeldMessages drží výhradní zámek nastavení a pak zamyká více místností.
        // Stejné pořadí brání cyklu při souběžném přiřazení a uvolnění zpráv.
        OutboundSettingsLock::shared($context);
        // Člověk před místnostmi, ve stejném pořadí jako sloučení lidí; souběžné sloučení počká, nebo ho stráž uvidí.
        $person = UnmergedPerson::share($this->personId);
        RoomRecords::lock($context, $source);
        $source->refresh();
        if ($source->person_id !== null || $source->assigned_room_id !== null) {
            throw self::alreadyAssigned();
        }

        $target = RoomRecords::forPerson($context, $person->id);
        $summary = app(RoomTimeline::class)->assignmentSummary($source->id);
        MoveMessages::redirect($context, $source, $target);
        $context->record(RoomAssigned::class, $source->id, ['target_room_id' => $target->id, 'person_id' => $target->person_id]);

        return ['room_id' => $target->id, 'person_id' => $target->person_id, 'moved_count' => $summary['moved_count'], 'unanswered_ids' => $summary['unanswered_ids']];
    }
}
