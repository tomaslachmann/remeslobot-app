<?php

namespace App\Domain\Documents\Totals;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\VatModes\VatModes;
use InvalidArgumentException;

/**
 * Vstup výpočtu za jednu položku (CONTEXT: Položka). Množství je desetinný řetězec ve tvaru
 * sloupce `numeric(12,3)`, jednotková cena v haléřích; záporné množství nebo cena je dobropis.
 * Jednotka do výpočtu nevstupuje: počítá se jen v jednotce položky.
 */
final readonly class LineItem
{
    /**
     * @param  string  $vatMode  jméno modulu z {@see VatModes}
     * @param  string|null  $vatCode  kód sazby z `vat_rates`; bez sazby jen v režimu, který DPH nepočítá
     *
     * @throws InvalidArgumentException když množství nemá tvar `numeric(12,3)`
     */
    public function __construct(
        public string $quantity,
        public int $unitPrice,
        public string $vatMode,
        public ?string $vatCode = null,
    ) {
        if (preg_match('/\A-?\d{1,9}(\.\d{1,3})?\z/', $quantity) !== 1) {
            throw new InvalidArgumentException("Množství „{$quantity}“ nemá tvar numeric(12,3).");
        }
    }

    /**
     * Částka položky v haléřích, half-up od nuly. Množství je v tisícinách, aby výpočet zůstal celočíselný.
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    public function amount(): int
    {
        /** @var numeric-string $quantity tvar hlídá konstruktor */
        $quantity = $this->quantity;

        return ExactAmount::mulDiv($this->unitPrice, (int) bcmul($quantity, '1000', 0), 1000);
    }
}
