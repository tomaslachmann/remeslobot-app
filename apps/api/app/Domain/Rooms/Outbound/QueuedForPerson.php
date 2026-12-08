<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;

/**
 * Čeká na člověka odchozí zpráva kanálu, který mu píše na identifikátor daného druhu (SMS na telefon,
 * e-mail na e-mail)? Kontakt si zpráva dohledá až při odeslání ({@see Addressee}), proto se ptá odebrání
 * identifikátoru: bez posledního čísla by zařazená zpráva skončila `failed`, protože nemá kam odejít.
 * Komu zpráva patří, rozhoduje stejné pravidlo jako odeslání ({@see Addressee::recipient()}).
 */
final readonly class QueuedForPerson
{
    public function __construct(private Channels $channels) {}

    public function awaits(string $companyId, string $personId, string $identifierType): bool
    {
        $channels = array_values(array_map(
            fn (Channel $channel) => $channel->name(),
            array_filter($this->channels->all(), fn (Channel $channel) => $channel->senderIdentifierType() === $identifierType),
        ));
        if ($channels === []) {
            return false;
        }

        return RoomMessage::query()
            ->where('direction', MessageDirection::Outbound)
            // `dispatching` si kontakt teprve dohledá: převzatá zpráva ještě neodešla.
            ->whereIn('status', [OutboundStatus::Queued, OutboundStatus::Dispatching])
            ->whereIn('channel', $channels)
            ->where(fn ($query) => $query
                ->whereIn('room_id', Room::query()->where('person_id', $personId)->select('id'))
                ->orWhereIn('reply_to_id', RoomMessage::query()->where('author_person_id', $personId)->select('id')))
            ->get(['room_id', 'reply_to_id'])
            ->contains(fn (RoomMessage $message) => Addressee::recipient($companyId, $message->room_id, $message->reply_to_id)->personId === $personId);
    }
}
