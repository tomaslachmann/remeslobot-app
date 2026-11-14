<?php

namespace App\Domain\Rooms\Phone;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Company;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;

/**
 * Spike #1006 (dočasné, do `main` nepatří): věta, kterou Bára v hovoru vyslovila, jako odchozí zpráva
 * kanálu hovoru v místnosti volajícího. Zapisuje se rovnou ve stavu `sent`: zazněla v hovoru, žádný
 * transport ji neposílá (dispečer bere jen čekající zprávy), takže SMS ani e-mail z ní nevznikne.
 * Produkční tvar (stav „nevysloveno“, oznámení AI jako první zpráva) řeší #45.
 */
final readonly class RecordSpokenReply implements Action, Free
{
    private const string SEND_WINDOW = 'company';

    public function __construct(
        public string $roomId,
        public string $replyToId,
        public string $body,
        public string $idempotencyKey,
        /** Jméno kanálu hovoru z registru kanálů. */
        public string $channel,
    ) {}

    public function handle(ActionContext $context): array
    {
        $room = AggregateLookup::find(Room::class, $this->roomId);
        RoomRecords::lock($context, $room);
        $room = RoomRedirect::resolve($room->id);
        $now = now()->toImmutable();

        $message = RoomMessage::query()->firstOrCreate(['idempotency_key' => $this->idempotencyKey], [
            'room_id' => $room->id,
            'direction' => MessageDirection::Outbound,
            'author_kind' => AuthorKind::Assistant,
            'channel' => app(Channels::class)->get($this->channel)->name(),
            'body' => $this->body,
            'reply_to_id' => $this->replyToId,
            'status' => OutboundStatus::Sent,
            'initiated_by' => InitiatedBy::Reply,
            'dispatch_after' => $now,
            'send_window' => self::SEND_WINDOW,
            'attempt' => 1,
            'local_date' => (string) Company::current()->timezone->localDate($now),
        ]);

        return ['message_id' => $message->id, 'room_id' => $room->id];
    }
}
