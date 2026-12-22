<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Company\CompanyRoles;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\AuthorKind;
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
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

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
        if ($source->assigned_room_id === null) {
            throw new Rejection('room_not_assigned', 'Tato místnost nemá přiřazeného člověka.');
        }
        // Místnost s člověkem a přesměrováním je místnost sloučeného (#1112): vrátit ji nejde, zprávy by se vrátily
        // sloučenému. Odmítne ji stráž `person_merged` s výsledným člověkem (#1113), bez zámku člověka: přesměrování
        // místnosti člověka zapisuje jen sloučení pod zámkem téže místnosti, takže je po něm už potvrzené.
        if ($source->person_id !== null) {
            UnmergedPerson::find($source->person_id);
        }

        // Cíl mohlo sloučení lidí přesměrovat dál, zatímco se čekalo na jeho zámek (#1112).
        $target = RoomRecords::lockCurrent($context, $source);
        [$outbound, $reopened, $settled] = $this->settleOutbound($context, $source, $target);
        // Vstupy, které mohl vzít tah nad cílem: přesunutá historie se do tahů nepočítá (#692).
        /** @var list<string> $turnInputs */
        $turnInputs = RoomMessage::query()->where('room_id', $target->id)->where('origin_room_id', $source->id)
            ->where('direction', MessageDirection::Inbound)->where('excluded_from_turn', false)->pluck('id')->all();

        // V cíli zůstane jen to, co z něj skutečně odešlo; historie z původní místnosti i neodeslané se vrací.
        $moved = RoomMessage::query()->where('room_id', $target->id)->where('origin_room_id', $source->id)
            ->where(fn (Builder $query) => $query->whereRaw('dispatched_room_id is distinct from ?', [$target->id])->orWhereIn('status', OutboundStatus::dropped()))
            ->update(['room_id' => $source->id, 'origin_room_id' => null, 'excluded_from_turn' => false]);
        $source->update(['assigned_room_id' => null]);
        $timeline = app(RoomTimeline::class);
        $returnedAt = $timeline->clock();
        // Každý tah založený dřív psal nad zprávami, které tu už nejsou, i kdyby je měl jen v historii (#692).
        $target->update(['assignment_returned_at' => $returnedAt->format('Y-m-d H:i:s.uP'), 'assignment_return_settled_at' => null]);
        $context->record(RoomUnassigned::class, $source->id, [
            'target_room_id' => $target->id,
            'person_id' => $target->person_id,
            'reopened_input_ids' => $reopened,
            'turn_input_ids' => $turnInputs,
            // Zprávy, které původní místnost dostala zpátky a nikdo na ně neodpověděl (rozhodnutí zakladatele 8. 11. 2026).
            'unanswered_input_ids' => $timeline->assignmentSummary($source->id)['unanswered_ids'],
            // Hodiny `app_clock()` jako `assignment_returned_at` a časy zpráv, ne začátek transakce z `occurred_at`
            // (ten má od #1294 mikrosekundy, ale jiné hodiny): tah těsně po vrácení se s nimi nesplete.
            'unassigned_at_ms' => $returnedAt->getTimestampMs(),
            // Tahy založené od přiřazení mohly mít vrácené zprávy v historii; přiřazení starší než sloupec čas nemá.
            'assigned_at_ms' => $source->assigned_at === null ? null : CarbonImmutable::parse($source->assigned_at)->getTimestampMs(),
            'message_ids' => $settled,
        ]);

        return ['room_id' => $source->id, 'target_room_id' => $target->id, 'moved_count' => $moved, ...$outbound];
    }

    /**
     * Zastaví zařazené odpovědi Báry na vracené vstupy (psal je tah s historií cílové místnosti, rozhodnutí
     * zakladatele 8. 11. 2026) a ukáže, co už odešlo přiřazenému člověku. Odpověď bez původu vznikla
     * v cíli, takže jiná místnost odchodu u ní není.
     *
     * @return array{array{sent_ids: list<string>, possibly_sent_ids: list<string>, withdrawn_ids: list<string>}, list<string>, list<string>} přehled, vstupy zastavených odpovědí a odchozí zprávy navázané na vrácení
     */
    private function settleOutbound(ActionContext $context, Room $source, Room $target): array
    {
        $inputs = RoomMessage::query()->where('room_id', $target->id)->where('origin_room_id', $source->id)
            ->where('direction', MessageDirection::Inbound)->select('id');
        // Stav může změnit výsledek od poskytovatele i bez zámku místnosti.
        $messages = RoomMessage::query()->where('room_id', $target->id)->where('direction', MessageDirection::Outbound)
            ->where(fn (Builder $query) => $query->where('origin_room_id', $source->id)->orWhereIn('reply_to_id', $inputs))
            ->orderBy('id')->lock('for no key update')->get();

        $settled = ['sent_ids' => [], 'possibly_sent_ids' => [], 'withdrawn_ids' => []];
        $reopened = [];
        foreach ($messages as $message) {
            if ($message->origin_room_id === null && $message->status === OutboundStatus::Queued && $message->author_kind === AuthorKind::Assistant) {
                StatusChange::apply($context, $message, OutboundStatus::Withdrawn, ['status_reason' => self::REPLY_WITHDRAWN]);
                $settled['withdrawn_ids'][] = $message->id;
                $reopened[(string) $message->reply_to_id] = true;
            } elseif ($message->origin_room_id === null || $message->dispatched_room_id === $target->id) {
                if (in_array($message->status, OutboundStatus::reached(), true)) {
                    $settled['sent_ids'][] = $message->id;
                } elseif (in_array($message->status, OutboundStatus::left(), true)) {
                    $settled['possibly_sent_ids'][] = $message->id;
                }
            }
        }

        return [$settled, array_map(strval(...), array_keys($reopened)), array_values(array_map(strval(...), $messages->modelKeys()))];
    }
}
