<?php

namespace App\Http\Resources\Proposals;

/**
 * Komu a kam odejde zpráva, o které karta rozhoduje: adresa v kanálu zprávy (číslo, e-mail) a jméno příjemce, když
 * je to jiný člověk než zákazník místnosti (kontaktní osoba), ať adresa nestojí pod cizím jménem (#788).
 */
final readonly class MessageRecipient
{
    public function __construct(public string $address, public ?string $name = null) {}
}
