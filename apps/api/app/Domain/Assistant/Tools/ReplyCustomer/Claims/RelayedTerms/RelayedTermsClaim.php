<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedTerms;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedDiscount\RelayedDiscountClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedWordsClaim;

/**
 * Tvrzení `relayed_terms` (#731, jiné než `tradesman_said` z ADR 0041): cena, termín nebo dostupnost z toho,
 * co řemeslník řekl. Odejde rovnou, druhá karta nevznikne (zakladatel 9. 11. 2026: „Odpověď odejde rovnou
 * (Recommended)“, „klikne na to, takze je to schvaleni vpodstate“), proto třída volná. Co neřekl, zastaví
 * kontrolní volání. Slevu nepodpírá, ta má vlastní druh ({@see RelayedDiscountClaim}).
 */
final readonly class RelayedTermsClaim extends RelayedWordsClaim implements Free
{
    public const string NAME = 'relayed_terms';

    public function name(): string
    {
        return self::NAME;
    }

    protected function description(): string
    {
        return 'Cena, termín nebo dostupnost (kdy má čas nebo kdy přijede), kterou řekl řemeslník a máš ji předat zákazníkovi. Slevu ne, ta má tvrzení relayed_discount. Jen když vstup má from tradesman_answer. Řekni to jeho slovy a nic nepřidávej.';
    }
}
