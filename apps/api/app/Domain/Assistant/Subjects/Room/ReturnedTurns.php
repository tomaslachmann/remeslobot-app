<?php

namespace App\Domain\Assistant\Subjects\Room;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Internal\TurnState;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * Tahy nad místností, kterých se vrácení přiřazení dotklo (#692), od nejstarších. I znovu otevřené:
 * opakované zpracování musí dojít ke stejnému výsledku.
 */
final readonly class ReturnedTurns
{
    private const string TIME = 'Y-m-d H:i:s.uP';

    /**
     * Založené nejpozději v `$before`, které vzaly některý ze vstupů `$inputIds` (pozice vstupu leží v rozsahu tahu).
     *
     * @param  list<string>  $inputIds
     * @return list<AssistantTurn>
     */
    public function covering(string $companyId, string $roomId, array $inputIds, CarbonImmutable $before): array
    {
        if ($inputIds === []) {
            return [];
        }

        return $this->turns($companyId, $roomId, fn ($turns) => $turns->where('created_at', '<=', $before->format(self::TIME))
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('room_messages as input')->whereIn('input.id', $inputIds)
                ->whereRaw('(input.created_at, input.id) <= (select created_at, id from room_messages where id = assistant_turns.last_input_id)')
                ->whereRaw('(assistant_turns.after_input_id is null or (input.created_at, input.id) > (select created_at, id from room_messages where id = assistant_turns.after_input_id))')));
    }

    /**
     * Běžely ve chvíli vrácení: založené před ním, buď běží dál, nebo skončily až po něm.
     *
     * @return list<AssistantTurn>
     */
    public function activeAt(string $companyId, string $roomId, CarbonImmutable $at): array
    {
        return $this->turns($companyId, $roomId, fn ($turns) => $turns->where('created_at', '<=', $at->format(self::TIME))
            ->where(fn ($active) => $active->where('state', TurnState::Running)->orWhere('updated_at', '>=', $at->format(self::TIME))));
    }

    /**
     * Založené mezi přiřazením a jeho vrácením, jejichž odpověď ještě čeká ve frontě.
     *
     * @return list<AssistantTurn>
     */
    public function withQueuedReplies(string $companyId, string $roomId, ?CarbonImmutable $assignedAt, CarbonImmutable $before): array
    {
        $keys = RoomMessage::query()->where('room_id', $roomId)->where('direction', MessageDirection::Outbound)->where('status', OutboundStatus::Queued)->pluck('idempotency_key');
        $ids = $keys->map(fn (?string $key) => $key === null ? null : TurnKey::turnId($key))->filter()->unique()->values()->all();

        if ($ids === []) {
            return [];
        }

        return $this->turns($companyId, $roomId, fn ($turns) => $turns->whereIn('id', $ids)->where('created_at', '<=', $before->format(self::TIME))
            ->when($assignedAt, fn ($bounded) => $bounded->where('created_at', '>=', $assignedAt?->format(self::TIME))));
    }

    /**
     * @param  callable(\Illuminate\Database\Eloquent\Builder<TurnRecord>): mixed  $filter
     * @return list<AssistantTurn>
     */
    private function turns(string $companyId, string $roomId, callable $filter): array
    {
        return CompanyContext::run($companyId, function () use ($roomId, $filter) {
            $turns = TurnRecord::query()->where(['subject_type' => RoomTurnSubject::NAME, 'subject_id' => $roomId]);
            $filter($turns);

            return array_values($turns->orderBy('created_at')->orderBy('id')->get()->map(fn (TurnRecord $record) => $record->turn())->all());
        });
    }
}
