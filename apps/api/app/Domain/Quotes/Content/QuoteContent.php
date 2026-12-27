<?php

namespace App\Domain\Quotes\Content;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\DiscountLines;
use App\Domain\Quotes\Discount\Targets\DiscountTarget;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Time\LocalDate;
use InvalidArgumentException;

/**
 * Kompletní obsah verze nabídky; sazby i součty dodá jedině DocumentTotals. Položky jdou v pořadí seznamu.
 *
 * Slevy (`$discounts`) jsou to, co řemeslník řekl; řádky slev z nich dopočítá kód ({@see DiscountLines}) a mezi položky
 * je volající nedává. `null` = beze změny: zápis verze vezme slevy upravované verze ({@see QuoteRevision::write()}),
 * takže úprava položek slevu neztratí; nová nabídka slevu nemá.
 */
final readonly class QuoteContent
{
    /**
     * @param  list<QuoteLine>  $lines
     * @param  list<AppliedDiscount>|null  $discounts
     */
    public function __construct(
        public array $lines,
        public string $priceBasis,
        public string $taxableDate,
        public ?string $validUntil = null,
        public PaymentMethod $paymentMethod = PaymentMethod::Cashless,
        public ?array $discounts = null,
    ) {}

    /** Týž obsah s platností `$validUntil`. */
    public function withValidity(?string $validUntil): self
    {
        return new self($this->lines, $this->priceBasis, $this->taxableDate, $validUntil, $this->paymentMethod, $this->discounts);
    }

    /**
     * Týž obsah se slevami `$discounts`.
     *
     * @param  list<AppliedDiscount>  $discounts
     */
    public function withDiscounts(array $discounts): self
    {
        return new self($this->lines, $this->priceBasis, $this->taxableDate, $this->validUntil, $this->paymentMethod, $discounts);
    }

    /**
     * Týž obsah, jehož položky pokračují v položkách s klíči `$keys` na stejném indexu (`null` = nová položka).
     *
     * @param  array<int, int|null>  $keys
     */
    public function continuing(array $keys): self
    {
        $lines = array_map(fn (QuoteLine $line, int $index): QuoteLine => $line->withKey($keys[$index] ?? null), $this->lines, array_keys($this->lines));

        return new self($lines, $this->priceBasis, $this->taxableDate, $this->validUntil, $this->paymentMethod, $this->discounts);
    }

    /** Týž obsah se slevou `$discount` za těmi, které už nese. */
    public function withDiscount(AppliedDiscount $discount): self
    {
        return $this->withDiscounts([...$this->discounts ?? [], $discount]);
    }

    /** Týž obsah bez slev s cílem `$target`. */
    public function without(DiscountTarget $target): self
    {
        return $this->withDiscounts(array_values(array_filter($this->discounts ?? [], fn (AppliedDiscount $discount): bool => $discount->target != $target)));
    }

    /** @throws Rejection */
    public function totals(): ComputedTotals
    {
        return $this->priced()[1];
    }

    /**
     * Řádky verze i s řádky slev, jejich součty a slevy, které ve verzi zůstaly (sleva na položku, která v ní není, zmizí).
     *
     * @return array{0: list<QuoteLine>, 1: ComputedTotals, 2: list<AppliedDiscount>}
     *
     * @throws Rejection
     */
    public function priced(): array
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

        $rates = VatRateSchedule::fromTable();
        $totals = DocumentTotals::compute($lines, $this->priceBasis, $date, $this->paymentMethod, $rates);
        if ($this->discounts === null || $this->discounts === []) {
            return [$this->lines, $totals, []];
        }
        [$rows, $discounts] = DiscountLines::of($this->lines, $totals, $this->discounts, PriceBases::registered()->get($this->priceBasis));
        $items = array_map(fn (QuoteLine $row): LineItem => new LineItem($row->quantity, $row->unitPrice, $row->vatMode, $row->vatCode), $rows);

        return [$rows, DocumentTotals::compute($items, $this->priceBasis, $date, $this->paymentMethod, $rates), $discounts];
    }
}
