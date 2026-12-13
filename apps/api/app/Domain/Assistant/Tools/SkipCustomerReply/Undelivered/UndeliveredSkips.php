<?php

namespace App\Domain\Assistant\Tools\SkipCustomerReply\Undelivered;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\UndeliveredFollowUps;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Tools\SkipCustomerReply\SkipCustomerReplyTool;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;

/**
 * Zpráva, která nesla odpověď za navazující tah, k zákazníkovi nedošla (#1993; rozhodnutí orchestrátora k review #2003 S1):
 * tah skončil bez zprávy, protože odpověď už odcházela s jinou ({@see SkipCustomerReplyTool::ALREADY_SENT}), a ta se
 * stáhla, nedoručila nebo ji řemeslník vzal zpět. Když od odpovědi na kartu tahu zákazníkovi nic jiného platného nejde
 * ({@see SkipCustomerReplyTool::sent()}), řemeslník dostane předání stejně jako u stažené odpovědi po vrácení přiřazení
 * ({@see UndeliveredFollowUps::handOver()}): pod klíčem tahu jednou, s `customer_notified: false`. Kandidáti jsou jen tahy,
 * které skončily, až když nedoručená zpráva už byla. Konzument logu, takže i po pádu workeru.
 */
final readonly class UndeliveredSkips implements Consumer
{
    public function __construct(
        private TurnFollowUps $followUps,
        private UndeliveredFollowUps $undelivered,
        private SkipCustomerReplyTool $skip,
    ) {}

    public function name(): string
    {
        return 'assistant.undelivered_skips';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $status = $event->is(MessageStatusChanged::class) && is_string($event->payload['status'] ?? null) ? OutboundStatus::tryFrom($event->payload['status']) : null;
        $message = in_array($status, OutboundStatus::dropped(), true) ? RoomMessage::query()->find($event->aggregateId) : null;

        if ($message?->created_at === null) {
            return;
        }
        $roomId = RoomRedirect::resolve($message->room_id)->id;
        foreach ($this->followUps->endedSince($event->companyId, AssistantMode::Customer, RoomRedirect::merged($roomId), $message->created_at) as $turn) {
            if ($this->skip->skippedAs($turn) === SkipCustomerReplyTool::ALREADY_SENT && ! $this->skip->sent($turn)) {
                $this->undelivered->handOver($turn, $roomId);
            }
        }
    }
}
