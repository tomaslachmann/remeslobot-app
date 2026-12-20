<?php

namespace App\Http\Resources\Proposals;

/**
 * Kudy a komu odejde zpráva, o které karta rozhoduje: kanál, adresa v něm (číslo, e-mail; chybí u kanálu bez adresy)
 * a jméno příjemce, když je to jiný člověk než zákazník místnosti (kontaktní osoba), ať adresa nestojí pod cizím
 * jménem (#788).
 */
final readonly class MessageRecipient
{
    public function __construct(public string $channel, public ?string $address = null, public ?string $name = null) {}
}
