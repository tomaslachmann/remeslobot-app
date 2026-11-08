<?php

namespace App\Domain\Assistant\Subjects\Room;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\Events\RoomUnassigned;
use App\Domain\Rooms\Outbound\Actions\WithdrawTurnReplies;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Co po vrácení přiřazení zůstalo u přiřazeného člověka (Jana) z rozhovoru vráceného člověka
 * (Petr; rozhodnutí zakladatele 8. 11. 2026, #692). Tah nad Petrovou místností spouští
 * {@see RoomTurnTrigger}; tady se řeší Janina strana:
 *
 * - tah, který vzal i Petrův vstup a jeho odpověď se zastavila nebo ještě neběžela, přestane platit
 *   a Bára Janě odpoví znovu novým tahem jen nad tím, co v její místnosti zbylo;
 * - karty z vrácených zpráv Bára zavře a v rozhovoru po nich zůstane krátká věta (Petrovi se
 *   případně zeptá znovu v jeho místnosti); stejně „Poslat znovu?“, kde jde věta o tom, že zpráva
 *   možná odešla.
 *
 * Konzument logu, takže i po pádu workeru: stažení i věta mají klíč události, opakování nic nezdvojí.
 * Tah nad Janou se spouští jobem, který bez nezodpovězených vstupů nic neudělá.
 */
final readonly class RoomUnassignmentSettlement implements Consumer
{
    public function __construct(
        private TurnJournal $journal,
        private Actions $actions,
        private Proposals $proposals,
        private AssistantPersonas $personas,
    ) {}

    public function name(): string
    {
        return 'assistant.room_unassignment';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(RoomUnassigned::class)) {
            return;
        }
        /** @var array{target_room_id: string, reopened_input_ids: list<string>, turn_input_ids?: list<string>, message_ids?: list<string>, unassigned_at_ms?: int} $payload */
        $payload = $event->payload;
        $target = $payload['target_room_id'];
        $running = $this->journal->running($event->companyId, RoomTurnSubject::NAME, $target);
        $unassignedAt = isset($payload['unassigned_at_ms']) ? CarbonImmutable::createFromTimestampMsUTC($payload['unassigned_at_ms']) : $event->occurredAt;
        $turns = $this->journal->coveringInputs($event->companyId, RoomTurnSubject::NAME, $target, $payload['turn_input_ids'] ?? [], $unassignedAt);

        $closedCards = 0;
        /** @var array<string, AssistantMode> $modes */
        $modes = [];
        foreach ($turns as $turn) {
            // Karty zavřít dřív, než se Jana dočká nového tahu: ten je pak v kontextu nevidí.
            $closedCards += $this->close($event, fn (Builder $cards) => $cards->where('turn_id', $turn->id));
            if ($this->stopReply($event, $turn, $payload['reopened_input_ids']) || $turn->id === $running?->id) {
                if (! $this->replyLeft($turn)) {
                    $this->journal->reopenTurn($turn);
                    $modes[$turn->mode->value] = $turn->mode;
                }
            }
        }

        $messages = $payload['message_ids'] ?? [];
        /** @var list<string> $unknown */
        $unknown = $messages === [] ? [] : RoomMessage::query()->whereKey($messages)->where('status', OutboundStatus::Unknown)->pluck('id')->all();
        $closedCards += $this->close($event, $this->aboutMessages(array_values(array_diff($messages, $unknown))));
        $closedUnknown = $this->close($event, $this->aboutMessages($unknown));

        if ($closedCards > 0) {
            $this->tell($event, $target, 'cards', fn ($persona) => 'Vrácením přiřazení tahle věc padla, tak jsem ji '.$persona->gender->pick('zavřela', 'zavřel').'. '
                .$persona->tradesmanAddress->pick('Kdyby bylo potřeba, zeptám se tě znovu.', 'Kdyby bylo potřeba, zeptám se vás znovu.'));
        }
        if ($closedUnknown > 0) {
            $this->tell($event, $target, 'unknown', fn ($persona) => 'Vrácením přiřazení se to změnilo, tak tu zprávu znovu posílat nebudu. Možná odešla, jistě to nevím. '
                .$persona->tradesmanAddress->pick('Když budeš chtít, napiš to po svém.', 'Když budete chtít, napište to po svém.'));
        }
        foreach ($modes as $mode) {
            dispatch(new RunAssistantTurn($event->companyId, RoomTurnSubject::NAME, $target, $mode));
        }
    }

    /** @param list<string> $messageIds */
    private function aboutMessages(array $messageIds): ?Closure
    {
        return $messageIds === [] ? null : fn (Builder $cards) => $cards->where(function (Builder $query) use ($messageIds) {
            foreach ($messageIds as $id) {
                // Karty zpráv (`WithdrawalQuestion`) mají klíč z ID zprávy, jiné karty takový klíč nemají.
                $query->orWhere('idempotency_key', 'like', "outbound:%{$id}:%");
            }
        });
    }

    /**
     * Zavře otevřené karty v místnosti, kterých se vrácení týká. Souběh s ťuknutím rozhodne podmíněný
     * zápis: zavřená karta dostane odpověď „už vyřízeno“, zodpovězená se nezavře.
     */
    private function close(StoredEvent $event, ?Closure $scope): int
    {
        if ($scope === null) {
            return 0;
        }
        $query = Proposal::query()->where('subject_type', RoomSubject::NAME)
            ->where('subject_id', $event->payload['target_room_id'])
            ->whereIn('status', ProposalStatus::open());
        $scope($query);

        $closed = 0;
        foreach ($query->orderBy('id')->get() as $card) {
            $result = $this->actions->run(Actor::assistant($event->companyId), new WithdrawProposal($card->id, anyOpen: true), "room.unassigned:{$event->id}:withdraw:{$card->id}");
            $closed += $result->ok() ? 1 : 0;
        }

        return $closed;
    }

    /**
     * Odpověď tahu, která ještě čeká ve frontě, neodejde; odpověď na vrácený vstup už zastavilo samo vrácení.
     *
     * @param  list<string>  $reopenedInputIds
     */
    private function stopReply(StoredEvent $event, AssistantTurn $turn, array $reopenedInputIds): bool
    {
        $result = $this->actions->run(Actor::system($event->companyId), new WithdrawTurnReplies($turn->subjectId, $turn->id), "room.unassigned:{$event->id}:replies:{$turn->id}");
        $withdrawn = $result->data['withdrawn_count'] ?? 0;

        return $withdrawn > 0 || in_array($turn->lastInputId, $reopenedInputIds, true);
    }

    /** Odešla Janě z tahu odpověď (nebo se k tomu chystá)? Pak ji už dostala, druhá by byla navíc. */
    private function replyLeft(AssistantTurn $turn): bool
    {
        return RoomMessage::query()->where('idempotency_key', 'like', "turn:{$turn->id}:%")
            ->whereIn('status', array_map(fn (OutboundStatus $status) => $status->value, OutboundStatus::left()))->exists();
    }

    /**
     * Věta od Báry v rozhovoru, ať řemeslník ví, proč karta zmizela. Klíč z události: opakování
     * ji nezdvojí; nejde-li založit, konzument transakci vrátí a událost se zpracuje znovu.
     *
     * @param  callable(AssistantPersona): string  $text
     */
    private function tell(StoredEvent $event, string $target, string $what, callable $text): void
    {
        $key = "room.unassigned:{$event->id}:notice:{$what}";

        RaisedProposal::require(
            $this->proposals->raise(Actor::assistant($event->companyId), new RaiseProposal(NoticeType::NAME, RoomSubject::NAME, $target, ['text' => $text($this->personas->of($event->companyId))], $key)),
            "Zpráva řemeslníkovi po vrácení přiřazení ({$key})",
        );
    }
}
