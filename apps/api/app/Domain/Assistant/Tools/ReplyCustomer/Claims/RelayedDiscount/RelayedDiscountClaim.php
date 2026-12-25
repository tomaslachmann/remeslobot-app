<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedDiscount;

use App\Domain\Actions\Risk\AlwaysPropose\AlwaysPropose;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedWordsClaim;
use App\Domain\Units\Money\StatesMoney;

/**
 * Tvrzení `relayed_discount` (#830): sleva z toho, co řemeslník řekl. Na rozdíl od ceny a termínu jde přes
 * kartu (zakladatel 9. 11. 2026: „Sleva dál vždy přes kartu“), i s povolenou oblastí: zakladatel 3. 11. 2026 chce
 * slevy vždy na potvrzení a 5. 11. 2026 slevu nepovoluje nikdy, ani větou. Proto `AlwaysPropose` (#1612): na povolení
 * se neptá, a na rozdíl od `AlwaysConfirm` tah za zákazníka neodmítne, ale založí kartu pro řemeslníka. Jen sleva, kterou
 * dává: že ji nedá, předá Bára rovnou tvrzením `relayed_terms` (zakladatel 13. 12. 2026: „Rovnou napsat (Doporučeno)“).
 */
final readonly class RelayedDiscountClaim extends RelayedWordsClaim implements AlwaysPropose, StatesMoney
{
    public const string NAME = 'relayed_discount';

    /** Pole u podkladu jeho slov: Bára k odpovědi přiložila tohle tvrzení. */
    public const string CLAIMED = 'discount_claimed';

    public function name(): string
    {
        return self::NAME;
    }

    /** Bára přiznala, že předává slevu: tvrzení ji pošle na kartu. Jestli ji řemeslník dává, říkají jen jeho slova. */
    public function marker(): string
    {
        return self::CLAIMED;
    }

    protected function description(): string
    {
        return 'Sleva, kterou tomuhle zákazníkovi dává řemeslník a máš ji předat nebo zopakovat: '.self::WHENCE.' Odpověď počká na jeho souhlas. Že slevu nedá, sem nepatří, to je tvrzení relayed_terms. Řekni to jeho slovy a nic nepřidávej.';
    }
}
