<?php

namespace App\Domain\Company\Vat;

/**
 * Výchozí sazba DPH firmy (CONTEXT: Výchozí sazba DPH; zakladatel 17. 11. 2026 k #524: „Výchozí sazba
 * firmy (Recommended)“): plátce má základní sazbu, neplátce sazbu nemá. Dostane ji položka, u které
 * sazbu nikdo neřekl a model ji nevrací: volná položka v náhledu diktátu (jen jako odhad, vystavení
 * ji nepřevezme; zakladatel 25. 11. 2026: „Zeptat se na sazbu (Doporučeno)“) a nová položka ceníku,
 * dokud ji řemeslník nepotvrdí. Jediné místo toho pravidla; vlastní sazbu firmy zatím nikdo nezadává.
 */
final readonly class DefaultVatCode
{
    /** Kód základní sazby v tabulce `vat_rates`. */
    public const string STANDARD = 'standard';

    public static function for(bool $vatPayer): ?string
    {
        return $vatPayer ? self::STANDARD : null;
    }
}
