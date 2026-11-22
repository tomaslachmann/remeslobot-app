<?php

namespace App\Domain\Rooms\Screening;

use App\Domain\People\Identifiers\Identifier;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Odesílatel, ze kterého nesmí vzniknout zákazník ani místnost: číslo řemeslníka a jeho
 * lidí, soukromý kontakt (#44). Příjem zprávy se ptá všech registrovaných modulů
 * (pod {@see RoomsServiceProvider::SENDER_SCREENS}) dřív, než odesílatele spáruje
 * s člověkem. Rozlišuje se jen podle identifikátoru, nikdy podle jména (vize v4, 3.1).
 * Jméno modulu je důvod vyřazení (`private_contact`), který příjem vrátí volajícímu.
 *
 * Vyřazení nesmí nic zapsat ani zalogovat obsah nebo identifikátor (zakladatel 2. 11. 2026, #237).
 */
interface SenderScreen extends Named
{
    /**
     * Volá se v `CompanyContext::run()` firmy, které zpráva přišla.
     *
     * @param  string|null  $recipientUserId  člen, kterému patří číslo, na které odesílatel píše nebo volá;
     *                                        `null`, když ho adaptér nezná
     */
    public function excludes(Identifier $sender, ?string $recipientUserId): bool;
}
