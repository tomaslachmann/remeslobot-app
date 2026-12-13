<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Subjects\Room\RoomTurnTrigger;
use App\Domain\Assistant\Tools\SkipCustomerReply\SkipCustomerReplyTool;
use App\Domain\Assistant\TurnHandoff;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;

/**
 * Bára řemeslníkovi slíbila, že to zákazníkovi předá, a zákazník to nakonec nemá. Řemeslník dostane předání
 * s `customer_notified: false`; nový tah se neplánuje. Předání patří do místnosti, kam se rozhovor vrátil, a pod klíčem
 * tahu vznikne jednou. Dvě cesty:
 * - vrácení přiřazení (#731; rozhodnutí manažera, review #737 kolo 2): odpověď navazujícího tahu se stáhla, nebo se tah
 *   zastavil; volá ho {@see RoomTurnTrigger}, nový tah by psal do vrácené místnosti s cizím kontextem;
 * - zpráva, která odpověď nesla za navazující tah, k zákazníkovi nedošla (#1993; rozhodnutí orchestrátora k review #2003 S1):
 *   tah skončil bez zprávy, protože odpověď už odcházela s jinou ({@see SkipCustomerReplyTool::ALREADY_SENT}), a ta se
 *   stáhla, nedoručila nebo ji řemeslník vzal zpět. Konzument logu, takže i po pádu workeru.
 */
final readonly class UndeliveredFollowUps implements Consumer
{
    public function __construct(
        private TurnFollowUps $followUps,
        private TurnSources $sources,
        private TurnHandoff $handoff,
        private CustomerOutbox $outbox,
        private SkipCustomerReplyTool $skip,
    ) {}

    public function name(): string
    {
        return 'assistant.undelivered_follow_ups';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $status = $event->is(MessageStatusChanged::class) && is_string($event->payload['status'] ?? null) ? OutboundStatus::tryFrom($event->payload['status']) : null;
        $message = in_array($status, OutboundStatus::dropped(), true) ? RoomMessage::query()->find($event->aggregateId) : null;

        if ($message !== null) {
            $this->coverDropped($event->companyId, $message);
        }
    }

    /**
     * Stažené odpovědi navazujících tahů na vstupy `$inputIds`.
     *
     * @param  list<string>  $inputIds  vstupy, jejichž odpověď se zastavila
     */
    public function replyWithdrawn(string $companyId, AssistantMode $mode, string $roomId, array $inputIds): void
    {
        foreach ($this->followUps->answering($companyId, $mode, $inputIds) as $turn) {
            if ($this->outbox->withdrawnSince($turn->lastInput(), $turn->id)) {
                $this->handOver($turn, $roomId);
            }
        }
    }

    /** Vrácení přiřazení zastavilo tah `$turn`; když jen navazoval, řemeslník dostane předání do `$roomId`. */
    public function turnStopped(AssistantTurn $turn, string $roomId): void
    {
        if ($this->sources->of($turn)->followsUp()) {
            $this->handOver($turn, $roomId);
        }
    }

    /**
     * Odchozí zpráva `$message` k zákazníkovi nedošla: navazující tahy, které mohla krýt (skončily, až když už byla), skončily
     * s „už odešlo“ a od odpovědi na jejich kartu zákazníkovi nic jiného nejde ({@see SkipCustomerReplyTool::sent()}).
     * Čte ve firmě z `CompanyContext::run()` volajícího.
     */
    private function coverDropped(string $companyId, RoomMessage $message): void
    {
        $roomId = RoomRedirect::resolve($message->room_id)->id;
        if ($message->created_at === null) {
            return;
        }
        foreach ($this->followUps->endedSince($companyId, AssistantMode::Customer, RoomRedirect::merged($roomId), $message->created_at) as $turn) {
            if ($this->skip->skippedAs($turn) === SkipCustomerReplyTool::ALREADY_SENT && ! $this->skip->sent($turn)) {
                $this->handOver($turn, $roomId);
            }
        }
    }

    /** Předání z tahu samého už řemeslníkovi říká, že se zákazník nic nedozvěděl. */
    private function handOver(AssistantTurn $turn, string $roomId): void
    {
        if (! $this->handoff->exists($turn)) {
            $this->handoff->lastResort($turn->movedTo($roomId), FallbackReason::NoCustomerReply);
        }
    }
}
