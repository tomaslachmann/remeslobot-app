<?php

namespace App\Domain\Dictation\Preview;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\Vat\DefaultVatCode;
use App\Domain\Crystallization\References\Reference;
use App\Domain\Crystallization\Values\Item\ItemValue;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\PriceBases\Gross\GrossBasis;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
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

    /** Sazba volné položky: výchozí sazba firmy ({@see DefaultVatCode}), plátce základní, neplátce žádná. */
    public ?string $freeItemVatCode;

    /**
     * @param  list<PriceListItem>  $items  potvrzené položky ceníku; z nepotvrzené se počítat nesmí
     * @param  'net'|'gross'  $priceBasis  `companies.price_basis` (CHECK `companies_price_basis_check`), jméno modulu ze `PriceBases`
     */
    public function __construct(
        array $items,
        public string $priceBasis,
        public bool $vatPayer,
        public LocalDate $taxableDate,
        public VatRateSchedule $rates,
    ) {
        $this->freeItemVatCode = DefaultVatCode::for($vatPayer);
        $indexed = [];

        foreach ($items as $item) {
            $indexed[$item->id] = $item;
        }

        $this->items = $indexed;
    }

    /**
     * Ceny firmy v aktivním kontextu firmy, den plnění je `$taxableDate`, bez něj dnešek firmy. Z ceníku načte jen
     * položky, na které blok odkazuje (`$references`); odkaz jinam než do ceníku se nečte.
     *
     * @param  list<Reference>  $references
     */
    public static function current(array $references, ?LocalDate $taxableDate = null): self
    {
        $company = Company::current();
        $priceBasis = $company->getAttribute('price_basis');

        if (! in_array($priceBasis, ['net', 'gross'], true)) {
            throw new LogicException('Firma nemá známý základ ceny.');
        }

        $ids = array_values(array_unique(array_map(
            fn (Reference $reference) => $reference->id,
            array_filter($references, fn (Reference $reference) => $reference->pool === ItemValue::NAME),
        )));

        return new self(
            $ids === [] ? [] : array_values(PriceListItem::confirmed()->whereIn('id', $ids)->get()->all()),
            $priceBasis,
            $company->vat_payer,
            $taxableDate ?? $company->today(),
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
     * množství, s množstvím mimo tvar `numeric(12,3)`, se sazbou, která k plátcovství firmy
     * nesedí (`standard` bez sazby a `non_payer` se sazbou jsou chyba programátora, #46), nebo
     * se sazbou, která ke dni plnění neplatí. Neznámý řádek, ne odmítnutí celého náhledu
     * (rozhodnutí orchestrátora v review #1155 podle „Neúplný součet (Recommended)“).
     */
    public function line(?string $quantity, int $unitPrice, ?string $vatCode): ?LineItem
    {
        if ($quantity === null || ($vatCode !== null) !== $this->vatPayer || ! $this->rateApplies($vatCode)) {
            return null;
        }

        $mode = $this->vatPayer ? new StandardMode : new NonPayerMode;

        try {
            return new LineItem($quantity, $unitPrice, $mode->name(), $vatCode);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Cena za jednotku `$unitPrice` řečená s DPH (sazba `$vatCode`) v základu ceny firmy (#1465, zakladatel 21. 12. 2026:
     * „Spočítá kód“): u plátce s cenami bez DPH je to jednotková cena bez DPH týmž výpočtem, jakým ji doklad uvádí
     * (`DocumentTotals`, `unit_price_net` u cen s DPH; 290 Kč při 21 % je 239,67 Kč); jinak je cena s DPH už cenou firmy
     * (ceny s DPH), nebo DPH není (neplátce). Sazba, která ke dni plnění neplatí, cenu nemění: položku odmítne
     * {@see DraftLine::forTotals()}.
     *
     * @throws Rejection když je částka mimo rozsah
     */
    public function fromVatInclusive(int $unitPrice, string $vatCode): int
    {
        $line = $this->line('1', $unitPrice, $vatCode);
        if ($line === null || ! $this->addsVat()) {
            return $unitPrice;
        }

        return DocumentTotals::compute([$line], (new GrossBasis)->name(), $this->taxableDate, PaymentMethod::Cashless, $this->rates)->lines[0]['unit_price_net'];
    }

    /** Přičte faktura firmy k ceně položky DPH (plátce s cenami bez DPH)? */
    public function addsVat(): bool
    {
        return $this->vatPayer && PriceBases::registered()->get($this->priceBasis)->excludesVat();
    }

    /** Platí sazba ke dni plnění? Jen vyhledání v tabulce sazeb, počítá `DocumentTotals`. */
    private function rateApplies(?string $vatCode): bool
    {
        if ($vatCode === null) {
            return true;
        }

        try {
            $this->rates->rateBp($vatCode, $this->taxableDate);

            return true;
        } catch (Rejection) {
            return false;
        }
    }
}
