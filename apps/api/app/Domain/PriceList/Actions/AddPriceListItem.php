<?php

namespace App\Domain\PriceList\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\Company;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\PriceList\Events\PriceListItemAdded;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Units\Unit;

/**
 * Přidá položku do ceníku jako nepotvrzenou, ať přišla odkudkoli: počítat a říkat se z ní dá, až
 * ji řemeslník potvrdí ({@see ConfirmPriceListItem}). Nepotvrzená položka ven nic neříká, proto ji
 * parťák v rozhovoru s řemeslníkem zapíše rovnou; zákazník nikdy (CONTEXT: Třída rizika).
 *
 * Jednotka mimo seznam je odmítnutí `unit_not_listed` se seznamem, aby se řemeslník upřesnil;
 * kód ji nepřevádí (CONTEXT: Jednotka). Sazbu má jen plátce: `standard` bez sazby a `non_payer`
 * se sazbou `DocumentTotals` nespočítá (#46).
 *
 * TODO(#269): převod hotového bloku `item` na tuto akci určí, odkud vezme základ ceny a kód sazby;
 * model je z diktátu nevrací.
 */
final readonly class AddPriceListItem implements Action, CustomerNever, FreeForUser
{
    /** Delší název by zbytečně plnil kontext modelu. */
    private const int NAME_LIMIT = 200;

    public function __construct(
        public string $name,
        public string $unit,
        public int $unitPrice,
        public string $priceBasis,
        public ?string $vatCode,
        public PriceListItemOrigin $origin,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $name = trim($this->name);
        if ($name === '' || mb_strlen($name) > self::NAME_LIMIT) {
            throw new Rejection('invalid_name', 'Položka potřebuje název, nejvýš na '.self::NAME_LIMIT.' znaků.');
        }
        $unit = Unit::tryFrom($this->unit)
            ?? throw new Rejection('unit_not_listed', 'Tuhle jednotku v seznamu nemám. Kterou ze seznamu myslíš?', ['units' => Unit::values()]);
        PriceListItem::assertPrice($this->unitPrice);
        $basis = PriceBases::registered()->find($this->priceBasis)
            ?? throw new Rejection('unknown_price_basis', 'Cena je buď bez DPH, nebo s DPH.', ['price_bases' => PriceBases::registered()->names()]);
        $this->assertVatCode(Company::current());

        $item = PriceListItem::query()->create([
            'name' => $name,
            'unit' => $unit,
            'unit_price' => $this->unitPrice,
            'currency' => 'CZK',
            'price_basis' => $basis->name(),
            'vat_code' => $this->vatCode,
            'state' => PriceListItemState::Unconfirmed,
            'origin' => $this->origin,
        ]);
        $context->record(PriceListItemAdded::class, $item->id, [
            'unit' => $unit->value,
            'unit_price' => $this->unitPrice,
            'price_basis' => $basis->name(),
            'vat_code' => $this->vatCode,
            'origin' => $this->origin->value,
        ]);

        return ['item_id' => $item->id, 'version' => 1];
    }

    /**
     * TODO(#48): co s položkami bez sazby, když se firma stane plátcem (a naopak), rozhodne až
     * převod položky na řádek dokladu; tady se kontroluje jen stav v okamžiku přidání.
     *
     * @throws Rejection
     */
    private function assertVatCode(Company $company): void
    {
        if ($company->vat_payer && $this->vatCode === null) {
            throw new Rejection('vat_code_required', 'Jsi plátce DPH, u položky potřebuju sazbu.');
        }
        if (! $company->vat_payer && $this->vatCode !== null) {
            throw new Rejection('vat_code_not_applicable', 'Nejsi plátce DPH, položka sazbu nemá.');
        }
        if ($this->vatCode === null) {
            return;
        }
        VatRateSchedule::fromTable()->rateBp($this->vatCode, $company->today());
    }
}
