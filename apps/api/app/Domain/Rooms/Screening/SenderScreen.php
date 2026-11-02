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
 */
interface SenderScreen extends Named
{
    /** Stálé jméno důvodu (`private_contact`), které příjem vrátí volajícímu. */
    public function name(): string;

    /**
     * Volá se v `CompanyContext::run()` firmy, které zpráva přišla.
     */
    public function excludes(Identifier $sender): bool;
}
