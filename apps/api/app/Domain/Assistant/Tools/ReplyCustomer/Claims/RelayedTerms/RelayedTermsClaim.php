<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedTerms;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedDiscount\RelayedDiscountClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedWordsClaim;

/**
 * Tvrzení `relayed_terms` (#731, jiné než `tradesman_said` z ADR 0041): cena, termín nebo dostupnost z toho,
 * co řemeslník k zákazníkovi řekl. Odejde rovnou, druhá karta nevznikne (zakladatel 9. 11. 2026: „Odpověď odejde
 * rovnou (Recommended)“, „klikne na to, takze je to schvaleni vpodstate“), proto třída volná. Platí i pro jeho
 * dřívější odpověď na kartu (#1989; zakladatel 13. 12. 2026 k ceně: „Ano, zopakuje sama (Doporučeno)“, novou cenu
 * sama nedává). Co neřekl, zastaví kontrolní volání. Slevu nepodpírá, ta má vlastní druh ({@see RelayedDiscountClaim}).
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
        return 'Cena, termín nebo dostupnost (kdy má čas nebo kdy přijede), kterou ti k tomuhle zákazníkovi řekl řemeslník a máš ji předat nebo zopakovat: '.self::WHENCE.' Slevu ne, ta má tvrzení relayed_discount. Řekni to jeho slovy a nic nepřidávej.';
    }
}
