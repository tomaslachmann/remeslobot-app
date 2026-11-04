<?php

namespace App\Domain\Conversation\Stream;

use App\Domain\Conversation\Events\EntryAdded;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;

/**
 * Každý nový záznam rozhovoru (odpověď parťáka, blok, návrh, zpráva z druhého telefonu) ohlásí
 * aplikacím vlastníka rozhovoru zprávou `entry_added`, ať si ho dočtou po kurzoru `seq`. Předání
 * gateway je účinek mimo databázi, proto jde jobem po commitu ({@see RelayStreamMessage}).
 * Starší záznamy aplikace dočte sama, konzument proto začíná od teď.
 */
final readonly class EntryRelay implements Consumer
{
    public function name(): string
    {
        return 'conversation.entry_relay';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(EntryAdded::class)) {
            return;
        }
        /** @var array{user_id: string, seq: int} $payload schéma typu události */
        $payload = $event->payload;

        dispatch(new RelayStreamMessage($event->companyId, $payload['user_id'], StreamMessage::entryAdded($payload['seq'])))->afterCommit();
    }
}
