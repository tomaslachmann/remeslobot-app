<?php

namespace App\Domain\Dictation\Preview;

use App\Domain\Company\Company;
use App\Domain\Crystallization\References\Reference;
use App\Domain\Crystallization\Values\Item\ItemValue;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\VatModes\NonPayer\NonPayerMode;
use App\Domain\Documents\VatModes\Standard\StandardMode;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\PriceList\PriceListItem;
use App\Support\Time\LocalDate;
use InvalidArgumentException;
use LogicException;

/**
 * Co náhled částek ({@see Totals}) potřebuje od firmy: potvrzený ceník (CONTEXT: Ceník), základ
 * ceny firmy (jeden na firmu, zakladatel 5. 11. 2026 k #25: „Jeden na firmu (Recommended)“),
 * jestli je plátce DPH, den plnění a sazby. Databázi čte jen {@see current()}, náhled sám je
 * čistý výpočet.
 */
final readonly class CompanyPrices
{
    /** @var array<string, PriceListItem> */
    private array $items;

    /**
     * @param  list<PriceListItem>  $items  potvrzené položky ceníku; z nepotvrzené se počítat nesmí
     * @param  string  $priceBasis  `companies.price_basis`, jméno modulu ze `PriceBases`
     * @param  string|null  $freeItemVatCode  sazba volné položky
     */
    public function __construct(
        array $items,
        public string $priceBasis,
        public bool $vatPayer,
        public LocalDate $taxableDate,
        public VatRateSchedule $rates,
        public ?string $freeItemVatCode = null,
    ) {
        $indexed = [];

        foreach ($items as $item) {
            $indexed[$item->id] = $item;
        }

        $this->items = $indexed;
    }

    /**
     * Ceny firmy v aktivním kontextu firmy, den plnění je dnešek firmy.
     *
     * TODO(#524): volná položka plátce dostane výchozí sazbu firmy (zakladatel u #524/#269:
     * „Výchozí sazba firmy (Recommended)“); do té doby ji náhled plátce nespočítá.
     */
    public static function current(): self
    {
        $company = Company::current();
        $priceBasis = $company->getAttribute('price_basis');

        if (! is_string($priceBasis)) {
            throw new LogicException('Firma nemá základ ceny.');
        }

        return new self(
            array_values(PriceListItem::confirmed()->get()->all()),
            $priceBasis,
            $company->vat_payer,
            $company->today(),
            VatRateSchedule::fromTable(),
        );
    }

    /** Potvrzená položka ceníku, na kterou hodnota slotu odkazuje; `null` u odkazu jinam nebo mimo ceník. */
    public function item(Reference $reference): ?PriceListItem
    {
        return $reference->pool === ItemValue::NAME ? $this->items[$reference->id] ?? null : null;
    }

    /**
     * Položka výpočtu v režimu DPH firmy; `null`, když ji `DocumentTotals` spočítat nemůže: bez
     * množství, s množstvím mimo tvar `numeric(12,3)`, nebo se sazbou, která k plátcovství
     * firmy nesedí (`standard` bez sazby a `non_payer` se sazbou jsou chyba programátora, #46).
     */
    public function line(?string $quantity, int $unitPrice, ?string $vatCode): ?LineItem
    {
        if ($quantity === null || ($vatCode !== null) !== $this->vatPayer) {
            return null;
        }

        $mode = $this->vatPayer ? new StandardMode : new NonPayerMode;

        try {
            return new LineItem($quantity, $unitPrice, $mode->name(), $vatCode);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
