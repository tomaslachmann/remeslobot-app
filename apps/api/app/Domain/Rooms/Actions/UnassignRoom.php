<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Company\CompanyRoles;
use App\Domain\Rooms\Events\RoomUnassigned;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use App\Domain\Rooms\Unassignment\ReturnedMessages;
use Carbon\CarbonImmutable;

/** Vrácení přiřazení původní místnosti, pouze na pokyn vlastníka; místnost sloučeného člověka ne (`person_merged`). */
final readonly class UnassignRoom implements Action, AlwaysConfirm, ConcernsCustomer, CustomerNever
{
    /** Důvod zastavení zařazené odpovědi na vstup, který se vrátil do původní místnosti. */
    public const string REPLY_WITHDRAWN = 'room_unassigned';

    public function __construct(public string $roomId) {}

    public function customerId(): ?string
    {
        return RoomCustomer::of($this->roomId);
    }

    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);

        $source = AggregateLookup::find(Room::class, $this->roomId);
        OutboundSettingsLock::shared($context);
        RoomRecords::lock($context, $source);
        $source->refresh();
        ReturnedMessages::requireAssigned($source);

        // Cíl mohlo sloučení lidí přesměrovat dál, zatímco se čekalo na jeho zámek (#1112).
        $target = RoomRecords::lockCurrent($context, $source);
        $messages = ReturnedMessages::of($source, $target, lock: true);
        $reopened = $this->withdraw($context, $messages);
        // Vstupy, které mohl vzít tah nad cílem: přesunutá historie se do tahů nepočítá (#692).
        /** @var list<string> $turnInputs */
        $turnInputs = RoomMessage::query()->where('room_id', $target->id)->where('origin_room_id', $source->id)
            ->where('direction', MessageDirection::Inbound)->where('excluded_from_turn', false)->pluck('id')->all();

        $moved = ReturnedMessages::returning($source, $target)
            ->update(['room_id' => $source->id, 'origin_room_id' => null, 'excluded_from_turn' => false]);
        $source->update(['assigned_room_id' => null]);
        $timeline = app(RoomTimeline::class);
        $returnedAt = $timeline->clock();
        // Každý tah založený dřív psal nad zprávami, které tu už nejsou, i kdyby je měl jen v historii (#692).
        $target->update(['assignment_returned_at' => $returnedAt->format('Y-m-d H:i:s.uP'), 'assignment_return_settled_at' => null]);
        $context->record(RoomUnassigned::class, $source->id, [
            'target_room_id' => $target->id,
            'reopened_input_ids' => $reopened,
            'turn_input_ids' => $turnInputs,
            // Zprávy, které původní místnost dostala zpátky a nikdo na ně neodpověděl (rozhodnutí zakladatele 8. 11. 2026).
            'unanswered_input_ids' => $timeline->assignmentSummary($source->id)['unanswered_ids'],
            // Hodiny `app_clock()` jako `assignment_returned_at` a časy zpráv, ne začátek transakce z `occurred_at`
            // (ten má od #1294 mikrosekundy, ale jiné hodiny): tah těsně po vrácení se s nimi nesplete.
            'unassigned_at_ms' => $returnedAt->getTimestampMs(),
            // Tahy založené od přiřazení mohly mít vrácené zprávy v historii; přiřazení starší než sloupec čas nemá.
            'assigned_at_ms' => $source->assigned_at === null ? null : CarbonImmutable::parse($source->assigned_at)->getTimestampMs(),
            'message_ids' => $messages->outbound,
        ]);

        return $messages->summary($source, $target, $moved);
    }

    /**
     * Zastaví zařazené odpovědi Báry na vracené vstupy: psal je tah s historií cílové místnosti (rozhodnutí
     * zakladatele 8. 11. 2026).
     *
     * @return list<string> vstupy zastavených odpovědí
     */
    private function withdraw(ActionContext $context, ReturnedMessages $messages): array
    {
        $reopened = [];
        foreach ($messages->withdrawn as $message) {
            StatusChange::apply($context, $message, OutboundStatus::Withdrawn, ['status_reason' => self::REPLY_WITHDRAWN]);
            $reopened[(string) $message->reply_to_id] = true;
        }

        return array_map(strval(...), array_keys($reopened));
    }
}
