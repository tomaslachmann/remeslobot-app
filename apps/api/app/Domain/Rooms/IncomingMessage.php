<?php

namespace App\Domain\Rooms;

/**
 * Příchozí zpráva tak, jak ji adaptér kanálu dostal od poskytovatele (webhook SMS, mail,
 * formulář výlohy), předtím než se ví, kdo ji poslal. Vstup {@see Inbox::receive()}.
 */
final readonly class IncomingMessage
{
    /**
     * @param  string  $channel  jméno registrovaného kanálu (`sms`)
     * @param  string  $provider  kdo zprávu doručil (`telnyx`, `storefront`); s `providerMessageId` ji určuje jednoznačně
     * @param  string  $providerMessageId  ID zprávy u poskytovatele; opakované doručení má stejné
     * @param  string|null  $senderAddress  číslo nebo adresa odesílatele, jak ji poslal poskytovatel; `null`, když ji neposlal (skryté číslo)
     * @param  string|null  $senderPersonId  odesílatel, kterého adaptér už zná (relace výlohy, odkaz do portálu); páruje se pak jen tímto
     * @param  string|null  $roomPersonId  čí je místnost, když za zákazníka píše kontaktní osoba. Adaptér ho smí předat
     *                                     jen s prokázaným původem (podepsaný token odkazu, vlastní směrování
     *                                     poskytovatele), nikdy z parametru požadavku: jinak by kdokoli psal do cizí
     *                                     místnosti. Neznámá kontaktní osoba pak vznikne bez role zákazník.
     * @param  string|null  $conversationKey  rozhovor u poskytovatele (`call_id`, vlákno mailu), stálý pro celý rozhovor.
     *                                        Jen u odesílatele bez člověka: zprávy téhož rozhovoru jdou do jedné místnosti
     *                                        bez člověka; bez klíče (i prázdného) má každá taková zpráva vlastní
     * @param  AuthorKind  $authorKind  `customer`, když píše zákazník (i kontaktní osoba) sám; `tradesman`, když obsah
     *                                  od zákazníka vložil do místnosti řemeslník (sdílení #85), přičemž `senderPersonId`
     *                                  je pořád ten, kdo skutečně psal. `assistant` se odmítne
     */
    public function __construct(
        public string $channel,
        public string $provider,
        public string $providerMessageId,
        public string $body,
        public ?string $senderAddress = null,
        public ?string $senderPersonId = null,
        public ?string $roomPersonId = null,
        public ?string $conversationKey = null,
        public AuthorKind $authorKind = AuthorKind::Customer,
    ) {}
}
