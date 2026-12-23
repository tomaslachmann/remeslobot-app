<?php

namespace App\Domain\Rooms\Outbound\ContactPerson;

use App\Domain\Rooms\InboundRouting\InboundRoutes;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\ChannelOffer;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\Initiated\InitiatedChannel;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Zpráva kontaktní osobě v místnosti zákazníka (#137, zakladatel 22. 12. 2026: „Do místnosti zákazníka (Doporučeno)“): kdo
 * do ní za zákazníka píše, tomu tam patří i odpověď, ať je dotaz a odpověď pohromadě. Místnost zůstává zákazníkova,
 * příjemce určuje vstup, na který zpráva odpovídá ({@see Addressee}): u kontaktní osoby její poslední zpráva v místnosti,
 * u člověka místnosti žádný. Dvojice (místnost, příjemce) tak vždy dá jeden vstup a zpráva nikdy nejde tomu druhému.
 *
 * Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class ContactThread
{
    public function __construct(private InboundRoutes $routes, private CustomerOutbox $outbox, private PersonContact $contact, private InitiatedChannel $initiated) {}

    /**
     * Místnost zákazníka, kam patří zpráva kontaktní osobě `$personId`: směrování ji tam posílá i teď ({@see InboundRoutes})
     * a její poslední zpráva v ní leží. Jinak `null` (nikdy nepsala, je kontaktem víc zákazníků, je sama zákazník, psala
     * naposledy z portálu): zpráva patří do její vlastní místnosti.
     */
    public function roomFor(string $personId): ?string
    {
        $customer = $this->routes->roomPersonId($personId);
        $room = $customer === null ? null : RoomCustomer::roomIdOfPerson($customer);

        return $room !== null && $this->inbound($personId)->first()?->room_id === $room ? $room : null;
    }

    /** `$personId`, když je v místnosti `$roomId` kontaktní osobou; `null` u člověka místnosti a místnosti bez člověka. */
    public function contact(string $roomId, ?string $personId): ?string
    {
        return $personId === null || in_array(RoomCustomer::of($roomId), [null, $personId], true) ? null : $personId;
    }

    /**
     * Vstup, na který odpovídá zpráva příjemci `$personId` v místnosti `$roomId`: poslední zpráva kontaktní osoby, u člověka
     * místnosti `null`. Kontaktní osoba bez zprávy v místnosti je chyba volajícího: bez vstupu by zpráva odešla zákazníkovi.
     */
    public function inputOf(string $roomId, ?string $personId): ?string
    {
        $contact = $this->contact($roomId, $personId);

        return $contact === null ? null : $this->inbound($contact)->where('room_id', RoomRedirect::resolve($roomId)->id)->first()->id
            ?? throw new LogicException('Kontaktní osoba v místnosti nemá zprávu, na kterou by šlo odpovědět.');
    }

    /** Patří zpráva místnosti `$roomId` odpovídající na vstup `$replyToId` příjemci `$personId` ({@see Addressee::recipient()}); bez něj člověku místnosti? */
    public function goesTo(string $roomId, ?string $replyToId, ?string $personId): bool
    {
        return Addressee::recipient(CompanyContext::active(), $roomId, $replyToId)->personId === ($personId ?? RoomCustomer::of($roomId));
    }

    /** Kanály, kterými jde příjemci `$personId` v místnosti `$roomId` teď napsat. */
    public function offer(string $roomId, ?string $personId): ChannelOffer
    {
        $input = $this->inputOf($roomId, $personId);

        return $input === null ? $this->contact->ofRoom($roomId) : $this->outbox->offer($roomId, $input);
    }

    /** Kanál, kterým zpráva bez volby kanálu příjemci odejde; `null`, když mu není kudy psát. */
    public function channel(string $roomId, ?string $personId): ?string
    {
        return $this->contact($roomId, $personId) === null ? $this->initiated->of($roomId) : $this->offer($roomId, $personId)->replyChannel;
    }

    /** @return Builder<RoomMessage> příchozí zprávy, které napsal `$personId`, od nejnovější */
    private function inbound(string $personId): Builder
    {
        return RoomMessage::query()->where('direction', MessageDirection::Inbound)->where('author_person_id', $personId)
            ->orderByDesc('created_at')->orderByDesc('id');
    }
}
