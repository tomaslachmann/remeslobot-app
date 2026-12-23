<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\RoomReplyChannel;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;

/**
 * Kanál, kterým jde zpráva odpovídající na vstup bez volby kanálu. Jediné místo tohoto pravidla: používá ho hranice
 * odchozích zpráv při odeslání, v nabídce kanálů i u věty o oznámení AI ({@see CustomerOutbox}) a podle něj dostane
 * tah zákazníka pokyny kanálu (#1036). Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class ReplyChannel
{
    public function __construct(private Channels $channels) {}

    /**
     * Kanál psané odpovědi na kanál vstupu `$inbound` ({@see Channel::replyVia()}). U kanálu bez vlastní cesty
     * k zákazníkovi ({@see RoomReplyChannel}, portál) místo něj kanál poslední zprávy, kterou autor vstupu sám
     * napsal jiným kanálem ({@see self::authorChannel()}); bez ní záloha kanálu (SMS).
     */
    public function of(RoomMessage $inbound): string
    {
        $channel = $this->channels->get($inbound->channel);
        $source = $channel instanceof RoomReplyChannel ? $this->authorChannel($inbound, $channel->name()) : null;

        return ($source === null ? $channel : $this->channels->get($source))->replyVia();
    }

    /**
     * Kanál poslední příchozí zprávy, kterou autor `$inbound` napsal sám (bez sdílení řemeslníkem) mimo kanál `$except`, v kterékoli
     * místnosti: kontaktní osoba píše SMS do místnosti zákazníka a dotaz z portálu do své (#137).
     */
    private function authorChannel(RoomMessage $inbound, string $except): ?string
    {
        return $inbound->author_person_id === null ? null : RoomMessage::query()
            ->where('direction', MessageDirection::Inbound)->where('author_kind', AuthorKind::Customer)
            ->where('author_person_id', $inbound->author_person_id)->where('channel', '<>', $except)
            ->orderByDesc('created_at')->orderByDesc('id')->first()?->channel;
    }
}
