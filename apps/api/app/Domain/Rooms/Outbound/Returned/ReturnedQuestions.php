<?php

namespace App\Domain\Rooms\Outbound\Returned;

/**
 * Otázky řemeslníkovi, jestli poslat zprávu, která kvůli vrácené změně neodešla ({@see ReturnedMessages}). Port pro
 * toho, kdo by vedle čekající otázky připravil zákazníkovi druhou zprávu o tomtéž: dokud řemeslník neodpoví, nemá
 * vzniknout. Platí pro každou věc, která se ptá ({@see ReturnedMatter}); podle druhu věci se tu nevětví.
 */
interface ReturnedQuestions
{
    /**
     * Čeká u řemeslníka otázka na zprávu ze šablony `$template` zákazníkovi z místnosti `$roomId` (i sloučených)?
     * Čte ve firmě z kontextu volajícího.
     */
    public function waitOn(string $roomId, string $template): bool;
}
