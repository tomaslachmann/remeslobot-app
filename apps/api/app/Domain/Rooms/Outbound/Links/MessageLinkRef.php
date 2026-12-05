<?php

namespace App\Domain\Rooms\Outbound\Links;

/**
 * Odkaz v odchozí zprávě: druh ({@see MessageLink}) a záznam, ze kterého modul druhu adresu složí (ID odkazu do
 * portálu). Nenese adresu ani nic, z čeho by ji složil někdo bez klíče modulu.
 */
final readonly class MessageLinkRef
{
    public function __construct(public string $kind, public string $ref) {}
}
