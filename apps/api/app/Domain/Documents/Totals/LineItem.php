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
     * @param  int|null  $differenceAmount  částka položky jako rozdíl dvou částek, ne množství × cena: oprava množstvím na
     *                                      dobropisu je rozdíl částky položky faktury po opravě a před ní, takže opravy po
     *                                      částech dají přesně částku položky (`CreditNoteContent`); jinak `null`.
     *                                      Může se lišit od množství × ceny o haléř (−1,5 h × 123,45 Kč = −185,17 Kč).
     *                                      TODO(#487): ať to posoudí účetní.
     *
     * @throws InvalidArgumentException když množství nemá tvar `numeric(12,3)`
     */
    public function __construct(
        public string $quantity,
        public int $unitPrice,
        public string $vatMode,
        public ?string $vatCode = null,
        public ?int $differenceAmount = null,
    ) {
        if (preg_match('/\A-?\d{1,9}(\.\d{1,3})?\z/', $quantity) !== 1) {
            throw new InvalidArgumentException("Množství „{$quantity}“ nemá tvar numeric(12,3).");
        }
    }

    /**
     * Částka položky v haléřích, half-up od nuly (nebo daný rozdíl). Množství je v tisícinách, aby výpočet zůstal
     * celočíselný.
     *
     * @throws Rejection když se částka nevejde do `bigint`
     */
    public function amount(): int
    {
        if ($this->differenceAmount !== null) {
            return $this->differenceAmount;
        }
        /** @var numeric-string $quantity tvar hlídá konstruktor */
        $quantity = $this->quantity;

        return ExactAmount::mulDiv($this->unitPrice, (int) bcmul($quantity, '1000', 0), 1000);
    }
}
