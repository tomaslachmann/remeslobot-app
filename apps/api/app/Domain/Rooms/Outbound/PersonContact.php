<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;

/**
 * Zpráva člověku, ne místnosti (#1921, zakladatel 11. 12. 2026: „vzdy poslat na kontakt to nedava smysl jinak.“):
 * jediné místo, které ví, kudy člověku napsat, i když ještě nenapsal, a které mu k tomu najde nebo založí místnost.
 * Člověk, který do místnosti psal, má nabídku místnosti ({@see CustomerOutbox::offer()}). Jinak jde zpráva na jeho
 * zapsaný kontakt: kanály, které na něj doručí ({@see ReachableChannels}), výchozí první v pořadí registru, a odejde
 * jen výslovně vybraným kanálem ({@see CustomerOutbox::send()}). Ostatní pravidla hlídá hranice odchozích zpráv beze
 * změny; zákaz kontaktu u zprávy za řemeslníka (původ `tradesman`) hranice nedrží, hlídá ho volající
 * (`PortalMessages`). Čte ve firmě z kontextu volajícího.
 *
 * Totéž platí pro kartu se zprávou za řemeslníka (`customer_reply`, termíny a zpráva z věty, #1926): místnost jí
 * najde nebo založí nástroj přes {@see ReachableRoom}, kanál první zprávy určí při odeslání {@see self::firstChannel()}.
 */
final readonly class PersonContact
{
    public function __construct(private CustomerOutbox $outbox, private ReachableChannels $reachable, private RoomTimeline $timeline, private Actions $actions) {}

    /** Kanály, kterými jde člověku `$personId` teď napsat, a výchozí z nich. */
    public function offer(string $personId): ChannelOffer
    {
        $room = RoomCustomer::roomIdOfPerson($personId);
        if ($room !== null && $this->timeline->replyInput($room, null) !== null) {
            return $this->outbox->offer($room);
        }
        $channels = $this->reachable->of(new Recipient(CompanyContext::active(), $room, $personId));

        return new ChannelOffer($channels, $channels[0] ?? null);
    }

    /**
     * Nabídka kanálů místnosti `$roomId` pro řemeslníka, který píše sám (#180): místnost s člověkem nabízí, kudy
     * napsat jemu ({@see self::offer()}), i když ještě nenapsal; místnost bez člověka jen nabídku místnosti.
     */
    public function ofRoom(string $roomId): ChannelOffer
    {
        $personId = RoomRedirect::find($roomId)?->person_id;

        return $personId === null ? $this->outbox->offer($roomId) : $this->offer($personId);
    }

    /**
     * Kanál první zprávy do místnosti `$roomId`, kde člověk ještě nenapsal: výchozí kanál jeho zapsaného kontaktu
     * ({@see self::offer()}). `null`, když už napsal (kanál určí odpověď na jeho zprávu), místnost nemá člověka
     * nebo mu není kudy psát.
     */
    public function firstChannel(string $roomId): ?string
    {
        $room = RoomRedirect::find($roomId);
        if ($room === null || $room->person_id === null || $this->timeline->replyInput($room->id, null) !== null) {
            return null;
        }

        return $this->offer($room->person_id)->replyChannel;
    }

    /**
     * Místnost člověka `$personId`, kam mu psát; když ji ještě nemá, založí ji pod klíčem `$idempotencyKey`.
     * `null`, když ji založit nejde (člověk mezitím sloučený).
     */
    public function room(Actor $actor, string $personId, string $idempotencyKey): ?string
    {
        $room = RoomCustomer::roomIdOfPerson($personId);
        if ($room !== null) {
            return $room;
        }
        $opened = $this->actions->run($actor, new OpenPersonRoom($personId), "{$idempotencyKey}:room")->data['room_id'] ?? null;

        return is_string($opened) ? $opened : null;
    }
}
