<?php

namespace App\Domain\Units\Money;

/**
 * Značka varianty, se kterou zpráva zákazníkovi mluví o penězích: druh tvrzení (cena, nabídka, faktura, sleva) nebo
 * oblast, kterou Bára u vlastní zprávy označila. U takové zprávy nález kontroly platí, i když ho její opakování
 * nepotvrdí (`ClaimCheck::verdict()`, #2381; zakladatel 25. 12. 2026: „U peněz rozpor = karta (Doporučeno)“).
 */
interface StatesMoney {}
