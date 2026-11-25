<?php

namespace App\Domain\Documents\VatRates;

/**
 * Výchozí sazba DPH firmy (zakladatel 17. 11. 2026 k #524: „Výchozí sazba firmy (Recommended)“):
 * plátce má základní sazbu, neplátce sazbu nemá. Dostane ji položka, u které sazbu nikdo neřekl
 * a model ji nevrací: volná položka v náhledu diktátu a nová položka ceníku, dokud ji řemeslník
 * nepotvrdí. Jediné místo toho pravidla; vlastní sazbu firmy zatím nikdo nezadává.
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
