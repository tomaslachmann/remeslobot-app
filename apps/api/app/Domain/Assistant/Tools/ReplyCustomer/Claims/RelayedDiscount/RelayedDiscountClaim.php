<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedDiscount;

use App\Domain\Actions\Risk\AlwaysPropose\AlwaysPropose;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedWordsClaim;

/**
 * Tvrzení `relayed_discount` (#830): sleva z toho, co řemeslník řekl. Na rozdíl od ceny a termínu jde přes
 * kartu (zakladatel 9. 11. 2026: „Sleva dál vždy přes kartu“), i s povolenou oblastí: zakladatel 3. 11. 2026 chce
 * slevy vždy na potvrzení a 5. 11. 2026 slevu nepovoluje nikdy, ani větou. Proto `AlwaysPropose` (#1612): na povolení
 * se neptá, a na rozdíl od `AlwaysConfirm` tah za zákazníka neodmítne, ale založí kartu pro řemeslníka.
 */
final readonly class RelayedDiscountClaim extends RelayedWordsClaim implements AlwaysPropose
{
    public const string NAME = 'relayed_discount';

    public function name(): string
    {
        return self::NAME;
    }

    protected function description(): string
    {
        return 'Sleva, kterou ti k tomuhle zákazníkovi řekl řemeslník a máš ji předat nebo zopakovat: '.self::WHENCE.' Odpověď počká na jeho souhlas. Řekni to jeho slovy a nic nepřidávej.';
    }
}
