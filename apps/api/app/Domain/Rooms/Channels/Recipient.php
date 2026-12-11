<?php

namespace App\Domain\Rooms\Channels;

use App\Domain\Rooms\Outbound\Dispatch\Addressee;

/**
 * Komu by odchozí zpráva místnosti patřila, ještě než vznikne (pravidlo {@see Addressee}):
 * podle něj modul odeslání řekne, jestli má kam poslat ({@see Transport::reaches()}).
 */
final readonly class Recipient
{
    public function __construct(
        public string $companyId,
        /** `null`: člověk místnost ještě nemá, první zpráva ji založí (#1921). */
        public ?string $roomId,
        public ?string $personId,
        /** Identifikátor, ze kterého přišel vstup, na který zpráva odpovídá (#1037); jinak `null`. */
        public ?string $senderIdentifierId = null,
    ) {}
}
