<?php

namespace App\Domain\PriceList\Check;

/**
 * Původ ceny řádku z ceníku (vize, princip 6: „Každé tvrzení má původ.“; #99): položka ceníku a cena za jednotku,
 * se kterou řádek počítal náhled. Nese ji řádek hotového bloku do akce, která blok přijme, a ta ji porovná
 * s ceníkem ({@see PriceListCheck}).
 */
final readonly class PreviewedPrice
{
    /** @param  int  $unitPrice  cena ceníku za jednotku v haléřích, jak ji viděl řemeslník v náhledu */
    public function __construct(public string $itemId, public int $unitPrice) {}
}
