<?php

namespace App\Domain\Rooms\Outbound\Route;

use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;

/**
 * Kudy půjde zpráva zákazníkovi, jak to rozhodla {@see MessageRoutes}: místnost, kanál a vstup, na který odpovídá.
 * Příjemce ({@see Addressee}) se skládá až na požádání, odeslání ho nepotřebuje.
 */
final readonly class MessageRoute
{
    public function __construct(public string $companyId, public string $roomId, public string $channel, public ?string $inboundId) {}

    /** Komu zpráva patří (pravidlo {@see Addressee}). Čte ve firmě z kontextu volajícího. */
    public function recipient(): Recipient
    {
        return Addressee::recipient($this->companyId, $this->roomId, $this->inboundId);
    }
}
