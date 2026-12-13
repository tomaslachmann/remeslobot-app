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
 * sama nedává). Co neřekl, zastaví kontrolní volání. Slevu, kterou dává, nepodpírá, ta má vlastní druh
 * ({@see RelayedDiscountClaim}). Že slevu nedá, je jeho rozhodnutí a odejde rovnou s tímhle druhem (zakladatel
 * 13. 12. 2026 k „Slevu jí nedávej“: „Rovnou napsat (Doporučeno)“; karta zůstává jen tam, kde se sleva dává).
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
        return 'Cena, termín, dostupnost (kdy má čas nebo kdy přijede) nebo to, že slevu nedá, co ti k tomuhle zákazníkovi řekl řemeslník a máš to předat nebo zopakovat: '.self::WHENCE.' Slevu, kterou dává, ne, ta má tvrzení relayed_discount. Řekni to jeho slovy a nic nepřidávej.';
    }
}
