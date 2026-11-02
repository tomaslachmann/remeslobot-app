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
     * @param  string|null  $senderAddress  číslo nebo adresa odesílatele, jak ji poslal poskytovatel; skryté číslo je `null` nebo cokoli neplatného
     * @param  string|null  $senderPersonId  odesílatel, kterého adaptér už zná (relace výlohy, odkaz do portálu); páruje se pak jen tímto
     * @param  string|null  $roomPersonId  čí je místnost, když za zákazníka píše kontaktní osoba; jinak místnost odesílatele
     */
    public function __construct(
        public string $channel,
        public string $provider,
        public string $providerMessageId,
        public string $body,
        public ?string $senderAddress = null,
        public ?string $senderPersonId = null,
        public ?string $roomPersonId = null,
    ) {}
}
