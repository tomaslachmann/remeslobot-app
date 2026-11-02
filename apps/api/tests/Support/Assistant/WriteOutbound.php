<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;

/**
 * Odchozí zpráva parťáka do místnosti, jak ji v testu zapíše {@see RecordingOutbox}.
 */
final readonly class WriteOutbound implements Action
{
    public function __construct(
        public string $roomId,
        public string $channel,
        public string $body,
        public string $initiatedBy,
    ) {}

    public function handle(ActionContext $context): array
    {
        $message = RoomMessage::query()->create([
            'room_id' => $this->roomId,
            'direction' => MessageDirection::Outbound,
            'author_kind' => AuthorKind::Assistant,
            'channel' => $this->channel,
            'body' => $this->body,
        ]);

        return ['message_id' => $message->id];
    }
}
