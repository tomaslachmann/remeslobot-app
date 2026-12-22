<?php

namespace App\Domain\Proposals;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Poznámky zákazníka o penězích, jak je smí číst zbytek aplikace (#1522): připomínka platby, její přeověření před
 * odesláním a složka Hlídače se ptají tady a třídu obsahu karty neznají. Pravidlo, která poznámka je o penězích, drží
 * obsah karty sám. Čte ve firmě volajícího.
 */
interface CustomerMoneyNotes
{
    /** Čeká u zákazníka z místnosti `$roomId` (i ve sloučených) poznámka o penězích na odpověď řemeslníka? */
    public function waitIn(string $roomId): bool;

    /** Přišla od zákazníka z místnosti `$roomId` poznámka o penězích od okamžiku `$since`, ať ji řemeslník mezitím vyřídil jakkoli? */
    public function raisedSince(string $roomId, DateTimeInterface $since): bool;

    /**
     * Na které poznámky o penězích z místnosti `$roomId` (i sloučených) řemeslník odpověděl. Dotaz si volající omezí a
     * seřadí sám.
     *
     * @return Builder<Proposal>
     */
    public function answeredIn(string $roomId): Builder;
}
