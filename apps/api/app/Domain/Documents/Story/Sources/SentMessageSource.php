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
use Illuminate\Database\Eloquent\Builder;

/**
 * Krok „odesláno“ (kanál a čas): zpráva zákazníkovi s vystavenou fakturou pod klíčem {@see IssuedMessageKey} odešla,
 * když přešla do stavu `sent` (čas té změny v logu zprávy). Každé opětovné poslání (#1512, klíč
 * {@see IssuedMessageKey::resend()}) je další krok „odesláno“ se svým kanálem. Zpráva, která ještě čeká, byla vrácena
 * nebo neodešla, krok nemá. Obsah zprávy ani adresát se nečtou.
 */
final readonly class SentMessageSource implements StorySource
{
    public const string KIND = 'sent';

    public function __construct(private EventLog $log) {}

    public function steps(Document $document): array
    {
        $resent = addcslashes(IssuedMessageKey::resendPrefix($document), '\\%_').'%';
        $messages = RoomMessage::query()->where('direction', MessageDirection::Outbound)
            ->where(fn (Builder $query) => $query->where('idempotency_key', IssuedMessageKey::of($document))->orWhere('idempotency_key', 'like', $resent))
            ->get(['id', 'channel', 'status']);
        $steps = [];
        foreach ($messages as $message) {
            $sent = in_array($message->status, OutboundStatus::reached(), true) ? $this->log->matching(MessageStatusChanged::class, ['status' => OutboundStatus::Sent->value], $message->id)[0] ?? null : null;
            if ($sent !== null) {
                $steps[] = new StoryStep(self::KIND, $sent->occurredAt, $sent->seq, channel: $message->channel);
            }
        }

        return $steps;
    }
}
