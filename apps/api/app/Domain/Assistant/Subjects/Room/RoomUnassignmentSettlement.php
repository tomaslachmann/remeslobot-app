<?php

namespace App\Domain\Assistant\Subjects\Room;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FollowUp\UndeliveredFollowUps;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\RunAssistantTurn;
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
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\Actions\SettleAssignmentReturn;
use App\Domain\Rooms\Events\RoomUnassigned;
use App\Domain\Rooms\Outbound\Actions\WithdrawTurnReplies;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\ClosingNote;
use App\Domain\Rooms\Outbound\Questions\Notes\Cards\CardsClosedNote;
use App\Domain\Rooms\Outbound\Questions\Notes\Cards\QuestionRestoredNote;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestions;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Co po vrácení přiřazení zůstalo u přiřazeného člověka (Jana) z rozhovoru vráceného člověka
 * (Petr; rozhodnutí zakladatele 8. 11. 2026, #692). Tah nad Petrovou místností spouští
 * {@see RoomTurnTrigger}; tady se řeší Janina strana:
 *
 * - tah, který běžel ve chvíli vrácení, vzal Petrův vstup nebo jehož odpověď ještě čekala ve frontě,
 *   přestane platit a Bára Janě odpoví znovu novým tahem jen nad tím, co v její místnosti zbylo;
 * - karty z vrácených zpráv Bára zavře, o tom, co s kartou, rozhoduje její modul, a v rozhovoru po
 *   nich zůstane krátká věta (Petrovi se případně zeptá znovu v jeho místnosti);
 * - „Poslat znovu?“ se zavře stejně, věta řekne, že zpráva možná odešla;
 * - poptávka, kterou tah nad vráceným vstupem založil, zůstane a řemeslník ji zkontroluje ({@see ReturnedEnquiries}, #738).
 *
 * Konzument logu, takže i po pádu workeru: stažení i věta mají klíč události, opakování nic nezdvojí.
 * Tah nad Janou se spouští jobem, který bez nezodpovězených vstupů nic neudělá.
 */
final readonly class RoomUnassignmentSettlement implements Consumer
{
    public function __construct(
        private TurnJournal $journal,
        private ReturnedTurns $turns,
        private Actions $actions,
        private Proposals $proposals,
        private AssistantPersonas $personas,
        private ProposalTypes $types,
        private WithdrawalQuestions $questions,
        private UndeliveredFollowUps $undelivered,
        private RestoredQuestions $restored,
        private ReturnedEnquiries $enquiries,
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
        /** @var array{target_room_id: string, reopened_input_ids: list<string>, turn_input_ids?: list<string>, message_ids?: list<string>, unassigned_at_ms?: int, assigned_at_ms?: int|null} $payload */
        $payload = $event->payload;
        $target = $payload['target_room_id'];
        $at = isset($payload['unassigned_at_ms']) ? CarbonImmutable::createFromTimestampMsUTC($payload['unassigned_at_ms']) : $event->occurredAt;
        $assignedAt = isset($payload['assigned_at_ms']) ? CarbonImmutable::createFromTimestampMsUTC($payload['assigned_at_ms']) : null;

        // Dřív než dotazy na tahy: tah založený do tohoto okamžiku ještě najdou, pozdější už vrácení vidí.
        $this->actions->run(Actor::system($event->companyId), new SettleAssignmentReturn($target), "room.unassigned:{$event->id}:settled");

        $covering = $this->byId($this->turns->covering($event->companyId, $target, $payload['turn_input_ids'] ?? [], $at));
        $active = $this->byId($this->turns->activeAt($event->companyId, $target, $at));
        $queued = $this->byId($this->turns->withQueuedReplies($event->companyId, $target, $assignedAt, $at));

        $cardsClosed = 0;
        $questionsRestored = 0;
        /** @var array<string, AssistantMode> $modes */
        $modes = [];
        foreach ($covering + $active + $queued as $id => $turn) {
            // Karty zavřít dřív, než se Jana dočká nového tahu: ten je pak v kontextu nevidí.
            // Nástupce otázky ze spojené místnosti leží u předchůdce (#619), vznikl ale z vrácené zprávy stejně jako karta u Jany.
            // Jiná karta tahu mimo cíl se nezavírá: předání, že se zákazník nic nedozvěděl, patří do vrácené místnosti.
            // Otázku, kterou nástupce nahradil, Bára obnoví (#794), ledaže vznikla taky nad vrácenou zprávou.
            $closed = isset($covering[$id]) ? $this->close($event, fn (Builder $cards) => $cards->where('turn_id', $id)
                ->where(fn (Builder $own) => $own->where('subject_id', $target)->orWhereNotNull('supersedes_id'))) : [];
            $cardsClosed += count($closed);
            $questionsRestored += $this->restored->restore($event, $closed, array_keys($covering));
            $stopped = $this->stopReply($event, $turn, $payload['reopened_input_ids']);
            if (($closed !== [] || $stopped || isset($active[$id])) && ! $this->replyLeft($turn)) {
                $this->journal->reopenTurn($turn);
                $this->undelivered->turnStopped($turn, $event->aggregateId);
                $modes[$turn->mode->value] = $turn->mode;
            }
        }

        // Dřív než nový tah nad Janou: poptávku ze smíšeného tahu do kontroly nevidí.
        foreach ($covering as $turn) {
            $this->enquiries->review($event, $target, $turn);
        }

        $this->tell($event, $target, [[new CardsClosedNote, $cardsClosed - $questionsRestored], [new QuestionRestoredNote, $questionsRestored], ...$this->closeMessageCards($event, $target, $payload['message_ids'] ?? [])]);

        foreach ($modes as $mode) {
            dispatch(new RunAssistantTurn($event->companyId, RoomTurnSubject::NAME, $target, $mode));
        }
    }

    /**
     * @param  list<AssistantTurn>  $turns
     * @return array<string, AssistantTurn>
     */
    private function byId(array $turns): array
    {
        return array_column($turns, null, 'id');
    }

    /**
     * Zavře karty, které se ptají na vrácené odchozí zprávy; klíč a větu dává modul otázky.
     *
     * @param  list<string>  $messageIds
     * @return list<array{ClosingNote, int}>
     */
    private function closeMessageCards(StoredEvent $event, string $target, array $messageIds): array
    {
        $closed = [];
        foreach (RoomMessage::query()->whereKey($messageIds)->orderBy('id')->get() as $message) {
            foreach ($this->questions->all() as $question) {
                $prefix = $question->keyPrefix($message->id);
                $closed[] = [$question->closingNote($message), count($this->close($event, fn (Builder $cards) => $cards->where('subject_id', $target)->where('idempotency_key', 'like', "{$prefix}%")))];
            }
        }

        return $closed;
    }

    /**
     * Zavře otevřené karty místností, kterých se vrácení týká (které, určí `$scope`), a jen ty, které se podle svého modulu
     * mají zavřít. Souběh s ťuknutím rozhodne podmíněný zápis: zavřená karta dostane odpověď „už
     * vyřízeno“, zodpovězená se nezavře. Vrací zavřené karty.
     *
     * @return list<Proposal>
     */
    private function close(StoredEvent $event, Closure $scope): array
    {
        $query = Proposal::query()->where('subject_type', RoomSubject::NAME)
            ->whereIn('status', ProposalStatus::open());
        $scope($query);

        $closed = [];
        foreach ($query->orderBy('id')->get() as $card) {
            $return = $this->types->get($card->type)->onRoomReturn($card);
            if (! $return->closes) {
                continue;
            }
            $result = $this->actions->run(Actor::assistant($event->companyId), new WithdrawProposal($card->id, anyOpen: true), "room.unassigned:{$event->id}:withdraw:{$card->id}");
            if ($result->ok()) {
                $closed[] = $card;
                if ($return->then !== null) {
                    $then = $this->actions->run(Actor::system($event->companyId), $return->then, "room.unassigned:{$event->id}:then:{$card->id}");
                    if (! $then->ok()) {
                        Log::warning('Po zavřené kartě z vráceného přiřazení se nepovedl navazující krok.', ['proposal_id' => $card->id, 'code' => $then->data['code'] ?? null, 'reason' => $then->reason]);
                    }
                }
            }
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

    /**
     * Odešla Janě z tahu skutečná odpověď (nebo se k tomu chystá)? Pak ji už dostala, druhá by byla
     * navíc. Šablona „ozvu se“ odpovědí není: slib by jinak zůstal viset.
     */
    private function replyLeft(AssistantTurn $turn): bool
    {
        return RoomMessage::query()->where('idempotency_key', 'like', TurnKey::ofTurn($turn->id).'%')->whereNull('template')
            ->whereIn('status', array_map(fn (OutboundStatus $status) => $status->value, OutboundStatus::left()))->exists();
    }

    /**
     * Věta od Báry v rozhovoru, ať řemeslník ví, proč karta zmizela: jedna na vrácení a druh. Klíč
     * z události: opakování ji nezdvojí; nejde-li založit, konzument transakci vrátí a událost se
     * zpracuje znovu.
     *
     * @param  list<array{ClosingNote, int}>  $closed
     */
    private function tell(StoredEvent $event, string $target, array $closed): void
    {
        $notes = [];
        $counts = [];
        foreach ($closed as [$note, $count]) {
            $notes[$note->group()] = $note;
            $counts[$note->group()] = ($counts[$note->group()] ?? 0) + $count;
        }
        foreach (array_filter($counts) as $group => $count) {
            $key = "room.unassigned:{$event->id}:notice:{$group}";
            RaisedProposal::require(
                $this->proposals->raise(Actor::assistant($event->companyId), new RaiseProposal(NoticeType::NAME, RoomSubject::NAME, $target, ['text' => $notes[$group]->sentence($this->personas->of($event->companyId), $count)], $key)),
                "Zpráva řemeslníkovi po vrácení přiřazení ({$key})",
            );
        }
    }
}
