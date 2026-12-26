<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Units\Unit;

/**
 * Co volání řeklo o řádku, jehož položka ceníku už neplatí (#524): podle toho se hledá jeho řádek konceptu
 * ({@see KeptDraftLines}). `null` = neřečeno.
 */
final readonly class SaidRetiredLine
{
    /** @param  ?int  $unitPrice  cena za jednotku v základu ceny firmy (cena řečená s DPH už přepočtená) */
    public function __construct(
        public string $priceListItemId,
        public string $name,
        public string $quantity,
        public ?Unit $unit,
        public ?int $unitPrice,
        public ?string $vatCode,
    ) {}
}
