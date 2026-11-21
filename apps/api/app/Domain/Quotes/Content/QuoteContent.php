<?php

namespace App\Domain\Quotes\Content;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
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

        return DocumentTotals::compute($lines, $this->priceBasis, $date, $this->paymentMethod, VatRateSchedule::fromTable());
    }
}
