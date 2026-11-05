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
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Events\RoomAssigned;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\MoveMessages;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Query\Builder;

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
        $messages = RoomMessage::query()->where('room_id', $source->id)->count();
        $answered = array_map(fn (OutboundStatus $status) => $status->value, OutboundStatus::reached());
        $unanswered = RoomMessage::query()->where('room_id', $source->id)
            ->where('direction', MessageDirection::Inbound)->where('author_kind', AuthorKind::Customer)
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('room_messages as reply')
                ->whereColumn('reply.company_id', 'room_messages.company_id')
                ->whereColumn('reply.reply_to_id', 'room_messages.id')
                ->where('reply.direction', MessageDirection::Outbound->value)->whereIn('reply.status', $answered))
            ->orderBy('created_at')->orderBy('id')->pluck('id')->all();
        MoveMessages::between($context, $source, $target);
        $source->update(['assigned_room_id' => $target->id]);
        $context->record(RoomAssigned::class, $source->id, ['target_room_id' => $target->id, 'person_id' => $target->person_id]);

        return ['room_id' => $target->id, 'person_id' => $target->person_id, 'moved_count' => $messages, 'unanswered_ids' => $unanswered];
    }
}
