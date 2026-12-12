<?php

namespace App\Domain\Documents\Story\Sources;

use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Documents\Story\StorySource;
use App\Domain\Documents\Story\StoryStep;
use App\Domain\Events\EventLog;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;

/**
 * Krok „odesláno“ (kanál a čas): zpráva zákazníkovi s vystavenou fakturou pod klíčem {@see IssuedMessageKey} odešla,
 * když přešla do stavu `sent` (čas té změny v logu zprávy). Zpráva, která ještě čeká, byla vrácena nebo neodešla,
 * krok nemá. Obsah zprávy ani adresát se nečtou.
 */
final readonly class SentMessageSource implements StorySource
{
    public const string KIND = 'sent';

    public function __construct(private EventLog $log) {}

    public function steps(Document $document): array
    {
        $message = RoomMessage::query()->where('idempotency_key', IssuedMessageKey::of($document->id))
            ->where('direction', MessageDirection::Outbound)->first(['id', 'channel', 'status']);
        if ($message === null || ! in_array($message->status, OutboundStatus::reached(), true)) {
            return [];
        }
        $sent = $this->log->matching(MessageStatusChanged::class, ['status' => OutboundStatus::Sent->value], $message->id)[0] ?? null;

        return $sent === null ? [] : [new StoryStep(self::KIND, $sent->occurredAt, $sent->seq, channel: $message->channel)];
    }
}
