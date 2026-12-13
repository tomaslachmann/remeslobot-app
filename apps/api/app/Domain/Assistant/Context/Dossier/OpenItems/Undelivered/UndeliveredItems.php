<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Undelivered;

use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Subjects\HistoryEnvelope;
use App\Domain\Assistant\Tools\ResendUndelivered\ResendUndeliveredTool;
use App\Domain\Company\Company;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\Undelivered\UndeliveredMessages;
use App\Domain\Rooms\RoomRedirect;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;

/**
 * Zpráva, která zákazníkovi nedošla (#1592, story #37 UC-6, {@see UndeliveredMessages}): fakt pro Báru, ne pravidlo. Podnět
 * k zamyšlení dává změna stavu zprávy (`room.message_status_changed`); co s tím, rozhodne ona. Ve složce je, kudy a kdy
 * zpráva šla, kód důvodu od poskytovatele, kdo ji zahájil, zkrácený text a kanály, kterými jde člověku teď napsat
 * (`reachable_channels`, {@see PersonContact::ofRoom()}, jediné pravidlo dosažitelnosti); prázdný seznam znamená, že nemá
 * kontakt, kudy zprávu poslat. `person_id` je pro nový pokus kartou ({@see ResendUndeliveredTool}).
 */
final readonly class UndeliveredItems implements OpenItemSource
{
    public const string NAME = 'undelivered_message';

    public function __construct(private UndeliveredMessages $undelivered) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        $roomId = $focus['room_id'];
        $message = $roomId === null ? null : $this->undelivered->latest(RoomRedirect::merged($roomId), $now);
        if ($roomId === null || $message === null) {
            return [];
        }
        $body = CustomerMessages::shortened($message->body, Dossier::BODY_LENGTH);

        return [[
            ...($focus['person_id'] === null ? [] : ['person_id' => $focus['person_id']]),
            'channel' => $message->channel,
            'sent_at' => IsoTimeRange::instantIn(HistoryEnvelope::time($message->created_at), Company::current()->timezone),
            'reason' => $message->status_reason,
            'initiated_by' => $message->initiated_by?->value,
            'body' => $body,
            ...($body === $message->body ? [] : ['body_truncated' => true]),
            // Kontakt z kontejneru až při čtení: registr otevřených věcí žije celý běh workeru.
            'reachable_channels' => app(PersonContact::class)->ofRoom($roomId)->channels,
        ]];
    }
}
