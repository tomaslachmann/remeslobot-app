<?php

namespace App\Domain\Quotes\Content;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\PriceList\PriceListItem;
use App\Support\Time\LocalDate;
use InvalidArgumentException;

/** Kompletní obsah verze nabídky; sazby i součty dodá jedině DocumentTotals. Položky jdou v pořadí seznamu. */
final readonly class QuoteContent
{
    /** @param list<QuoteLine> $lines */
    public function __construct(
        public array $lines,
        public string $priceBasis,
        public string $taxableDate,
        public ?string $validUntil = null,
        public PaymentMethod $paymentMethod = PaymentMethod::Cashless,
    ) {}

    /** Týž obsah s platností `$validUntil`. */
    public function withValidity(?string $validUntil): self
    {
        return new self($this->lines, $this->priceBasis, $this->taxableDate, $validUntil, $this->paymentMethod);
    }

    /** @throws Rejection */
    public function totals(): ComputedTotals
    {
        if ($this->lines === []) {
            throw new Rejection('quote_lines_required', 'Nabídka potřebuje položky v určeném pořadí.');
        }
        if (PriceBases::registered()->find($this->priceBasis) === null) {
            throw new Rejection('invalid_price_basis', 'Neznámý základ ceny nabídky.');
        }
        try {
            $date = LocalDate::fromString($this->taxableDate);
            if ($this->validUntil !== null) {
                LocalDate::fromString($this->validUntil);
            }
        } catch (InvalidArgumentException) {
            throw new Rejection('invalid_quote_date', 'Den plnění a platnost musí být platné datum.');
        }
        $lines = [];
        foreach ($this->lines as $line) {
            $lines[] = $line->forTotals();
        }
        // Databáze má typ `uuid`, takže totéž ID ve velkých i malých písmenech je jedna položka.
        $items = array_values(array_unique(array_map(
            strtolower(...),
            array_filter(array_map(fn (QuoteLine $line) => $line->priceListItemId, $this->lines), 'is_string'),
        )));
        // Položku ceníku cizí firmy RLS nevrátí, takže neprojde stejně jako neexistující.
        if ($items !== [] && PriceListItem::query()->whereIn('id', $items)->count() !== count($items)) {
            throw new Rejection('unknown_price_list_item', 'Položka ceníku nabídky neexistuje.');
        }

        return DocumentTotals::compute($lines, $this->priceBasis, $date, $this->paymentMethod, VatRateSchedule::fromTable());
    }
}
