<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Company\CompanyRoles;
use App\Domain\Rooms\Events\RoomUnassigned;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\Builder;

/** Vrácení přiřazení původní místnosti, pouze na pokyn vlastníka. */
final readonly class UnassignRoom implements Action, AlwaysConfirm, CustomerNever
{
    public function __construct(public string $roomId) {}

    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::Tradesman) {
            throw new Rejection('tradesman_required', 'Přiřazení může vrátit jen řemeslník.');
        }
        CompanyRoles::requireOwner($context);

        $source = AggregateLookup::find(Room::class, $this->roomId);
        OutboundSettingsLock::shared($context);
        RoomRecords::lock($context, $source);
        $source->refresh();
        if ($source->assigned_room_id === null) {
            throw new Rejection('room_not_assigned', 'Tato místnost nemá přiřazeného člověka.');
        }

        $target = AggregateLookup::find(Room::class, $source->assigned_room_id);
        RoomRecords::lock($context, $target);
        [$sent, $possiblySent] = $this->outbound($source, $target);

        $moved = RoomMessage::query()->where('room_id', $target->id)->where('origin_room_id', $source->id)
            ->where(fn (Builder $query) => $query->whereNull('status')->orWhereNotIn('status', OutboundStatus::left()))
            ->update(['room_id' => $source->id, 'origin_room_id' => null, 'excluded_from_turn' => false]);
        $source->update(['assigned_room_id' => null]);
        $context->record(RoomUnassigned::class, $source->id, ['target_room_id' => $target->id]);

        return [
            'room_id' => $source->id,
            'target_room_id' => $target->id,
            'moved_count' => $moved,
            'sent_ids' => $sent,
            'possibly_sent_ids' => $possiblySent,
        ];
    }

    /**
     * Odpověď na přesunutý vstup lze ukázat i bez původu. Bez původu se však žádná zpráva nepřesouvá.
     *
     * @return array{list<string>, list<string>}
     */
    private function outbound(Room $source, Room $target): array
    {
        $inputs = RoomMessage::query()->where('room_id', $target->id)->where('origin_room_id', $source->id)
            ->where('direction', MessageDirection::Inbound)->select('id');
        // Stav může změnit výsledek od poskytovatele i bez zámku místnosti.
        $messages = RoomMessage::query()->where('room_id', $target->id)->where('direction', MessageDirection::Outbound)
            ->where(fn (Builder $query) => $query->where('origin_room_id', $source->id)->orWhereIn('reply_to_id', $inputs))
            ->orderBy('id')->lock('for no key update')->get(['id', 'status']);

        $sent = [];
        $possiblySent = [];
        foreach ($messages as $message) {
            if (in_array($message->status, OutboundStatus::reached(), true)) {
                $sent[] = $message->id;
            } elseif (in_array($message->status, OutboundStatus::left(), true)) {
                $possiblySent[] = $message->id;
            }
        }

        return [$sent, $possiblySent];
    }
}
