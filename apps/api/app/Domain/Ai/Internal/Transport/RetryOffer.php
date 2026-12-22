<?php

namespace App\Domain\Ai\Internal\Transport;

use Throwable;

/**
 * Tělo odpovědi jednoho pokusu skončilo (přerušeným spojením, nebo koncem bez chyby) a transport
 * má ještě pokus na opakování. Rozhoduje ten, kdo stream čte, protože jen on ví, jestli je odpověď
 * celá: když čte dál, transport počká, pošle request znovu a další události patří novému pokusu
 * od začátku; když přestane, nic dalšího se nepošle.
 */
final readonly class RetryOffer
{
    /**
     * @param  Throwable|null  $cause  chyba, která čtení přerušila; `null` = tělo skončilo bez chyby
     */
    public function __construct(public ?Throwable $cause) {}
}
