<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedDiscount;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedWordsClaim;

/**
 * Tvrzení `relayed_discount` (#830): sleva z toho, co řemeslník řekl. Na rozdíl od ceny a termínu jde přes
 * kartu (zakladatel 9. 11. 2026: „Sleva dál vždy přes kartu“). `AlwaysConfirm` nejde, tah za zákazníka by
 * rovnou odmítla.
 *
 * TODO(#58): povolení oblasti by pustilo i slevu; zakladatel 3. 11. 2026 chce slevy vždy na potvrzení.
 */
final readonly class RelayedDiscountClaim extends RelayedWordsClaim implements ConfirmUntilGranted
{
    public const string NAME = 'relayed_discount';

    public function name(): string
    {
        return self::NAME;
    }

    protected function description(): string
    {
        return 'Sleva, kterou řekl řemeslník a máš ji předat zákazníkovi. Odpověď počká na jeho souhlas. Jen když vstup má from tradesman_answer. Řekni to jeho slovy a nic nepřidávej.';
    }
}
