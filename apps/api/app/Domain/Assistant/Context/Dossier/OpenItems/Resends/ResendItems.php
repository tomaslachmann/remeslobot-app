<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Resends;

use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Subjects\HistoryEnvelope;
use App\Domain\Company\Company;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Domain\Rooms\Outbound\Resend\ResendJudgments;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;

/**
 * Zprávy, které řemeslník schválil „Poslat znovu?“ a které čekají na úsudek, protože zákazník mezitím napsal
 * (#199, {@see ResendJudgments}). Ve složce je zpráva, kterou má Bára poslat znovu (vlastní text parťáka, zkrácený
 * jako ostatní zprávy), a kdy ji řemeslník schválil; co zákazník napsal po ní, je v `recent_messages`.
 */
final readonly class ResendItems implements OpenItemSource
{
    public const string NAME = 'resend_waiting';

    public function __construct(private ResendJudgments $judgments) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        if ($focus['room_id'] === null) {
            return [];
        }
        $timezone = Company::current()->timezone;

        return array_map(function (array $waiting) use ($timezone): array {
            $message = $waiting['message'];
            $body = CustomerMessages::shortened($message->body, Dossier::BODY_LENGTH);

            return [
                'message_id' => $message->id,
                'channel' => $message->channel,
                'sent_at' => IsoTimeRange::instantIn(HistoryEnvelope::time($message->created_at), $timezone),
                'body' => $body,
                ...($body === $message->body ? [] : ['body_truncated' => true]),
                'resend_approved_at' => IsoTimeRange::instantIn($waiting['blocked']->occurredAt, $timezone),
                'stopped_because' => $waiting['blocked']->payload['reason'] ?? null,
            ];
        }, $this->judgments->inRoom($focus['room_id'], $limit));
    }
}
