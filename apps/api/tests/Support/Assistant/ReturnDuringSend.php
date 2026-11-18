<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Rooms\Outbound\OutboundMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;

/** Port odchozích zpráv, ve kterém přijde vrácení přiřazení až po poslední kontrole tahu (#692). */
final class ReturnDuringSend implements OutboundMessages
{
    public ?Result $result = null;

    public function __construct(private readonly mixed $test) {}

    public function send(Actor $actor, OutboundMessage $message, string $idempotencyKey): Result
    {
        RoomReturnScene::undo($this->test);

        return $this->result = app(OutboundQueue::class)->send($actor, $message, $idempotencyKey);
    }

    public function stored(Actor $actor, array $roomIds, string $body, ?string $channel, string $idempotencyKey, bool $waitsForWindow): ?Result
    {
        return app(OutboundQueue::class)->stored($actor, $roomIds, $body, $channel, $idempotencyKey, $waitsForWindow);
    }
}
