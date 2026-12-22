<?php

namespace App\Domain\Rooms\Outbound\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Events\RoomUnassigned;
use App\Domain\Rooms\Outbound\MessageSteps;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestion;
use App\Domain\Rooms\RoomRedirect;

/**
 * Odchozí zpráva změnila stav (datový model §9.4); obsah ani adresát v payloadu nejsou. Nese
 * pokus a kód důvodu, ať konzumenti (deník, otázky řemeslníkovi) pracují se stavem v okamžiku
 * změny, ne s aktuálním, a `ask`: jakou otázku řemeslníkovi stažení zakládá (modul
 * {@see WithdrawalQuestion}). Stažení při převzetí nese den firmy (`local_date`), za který převzetí
 * počítalo strop; podle něj vznikne otázka po stropu (review #186, kolo 3, O2). Od verze 2 nese autora zprávy (`author`).
 *
 * Parťák se zamyslí jen nad zprávou, která k zákazníkovi nedošla nebo o které se to neví; běžné
 * přechody (`queued → dispatching → sent → delivered → read`) jsou technické.
 */
final class MessageStatusChanged implements AsksTradesman, Cueing, TellsConversation
{
    /** Důvody, u kterých není nad čím se zamýšlet: oprava přiřazení se člověka v místnosti netýká. */
    private const array QUIET_REASONS = [UnassignRoom::REPLY_WITHDRAWN];

    /** Úkon „Vrátit“ podle stavu, do kterého zprávu převedl: neodejde vůbec, nebo se zrušil jen její nový pokus. */
    private const array UNDO_ACTIONS = [
        OutboundStatus::Undone->value => 'message_undone',
        OutboundStatus::Unknown->value => 'resend_undone',
    ];

    public function name(): string
    {
        return 'room.message_status_changed';
    }

    public function version(): int
    {
        return 2;
    }

    public function aggregate(): string
    {
        return 'room_message';
    }

    public function payload(): array
    {
        return [
            'room_id' => Field::id(),
            'author' => Field::oneOf(...AuthorKind::cases()),
            'status' => Field::oneOf(...OutboundStatus::cases()),
            'attempt' => Field::integer(),
            'reason' => Field::code()->nullable(),
            'ask' => Field::code()->nullable(),
            'local_date' => Field::date()->nullable(),
        ];
    }

    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        /** @var array{room_id: string, status: string, reason?: string|null} $payload schéma typu události */
        $payload = $event->payload;

        if (! in_array(OutboundStatus::from($payload['status']), self::cueingStatuses(), true)
            || in_array($payload['reason'] ?? null, self::QUIET_REASONS, true)) {
            return null;
        }
        $room = RoomRedirect::find($payload['room_id']);

        return $room === null ? null : CueSubject::room($room->id);
    }

    /**
     * Z přímých úkonů řemeslníka se hlásí jen „Vrátit“ u zprávy, kterou napsal sám: zpráva neodejde (`undone`), nebo se
     * ruší jen nový pokus zprávy, o které se neví, jestli došla (`unknown`). Jiný jeho přímý úkon zprávu do těchto stavů
     * nepřevede; stažení při vrácení přiřazení hlásí {@see RoomUnassigned}. O vrácení své zprávy ví Bára z kroku, kterému
     * se změnil stav ({@see MessageSteps::changed()}). Verze 1 autora nenese, takže o ní typ nic neříká.
     */
    public function toldFacts(array $events): array
    {
        $told = [];
        foreach ($events as $event) {
            $action = self::UNDO_ACTIONS[$event->payload['status']] ?? null;
            if ($action !== null && ($event->payload['author'] ?? null) === AuthorKind::Tradesman->value) {
                $told[$event->id] = ['action' => $action, 'message_id' => $event->aggregateId, 'room_id' => $event->payload['room_id'], 'status' => $event->payload['status']];
            }
        }

        return $told;
    }

    /**
     * Zpráva k zákazníkovi nedošla, nebo se to neví.
     *
     * @return list<OutboundStatus>
     */
    private static function cueingStatuses(): array
    {
        return [...OutboundStatus::dropped(), OutboundStatus::Unknown];
    }
}
