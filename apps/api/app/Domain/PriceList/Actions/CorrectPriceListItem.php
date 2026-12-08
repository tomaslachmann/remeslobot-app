<?php

namespace App\Domain\PriceList\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\PriceList\Events\PriceListItemCorrected;
use App\Domain\PriceList\PriceListItem;

/**
 * Opraví nepotvrzenou položku (#525, story #524 UC-5): název, jednotku, cenu a sazbu naráz, vstup je celá nová
 * podoba položky. Kontroly jsou stejné jako u přidání ({@see AddPriceListItem}); položka zůstává nepotvrzená a pak
 * ji řemeslník potvrdí jako novou. Nepotvrzená položka ven nic neříká, proto ji parťák na pokyn řemeslníka opraví
 * sama bez podpisu (zakladatel 25. 11. 2026: „nepotvrzenou položku Bára opraví sama“), jako přidání. Opraví i
 * sazbu položky, kterou po změně plátcovství nejde potvrdit.
 *
 * Potvrzenou položku oprava nemění (`already_confirmed`): změnu názvu, jednotky ani sazby potvrzené položky
 * zakladatel nerozhodl, dnešní cesta je vyřadit ({@see RetirePriceListItem}) a přidat novou.
 */
final readonly class CorrectPriceListItem implements CustomerNever, ExpectsVersion, FreeForUser
{
    public function __construct(
        public string $itemId,
        public int $expectedVersion,
        public string $name,
        public string $unit,
        public int $unitPrice,
        public ?string $vatCode,
    ) {}

    /**
     * @throws Rejection `not_a_member`, `item_retired`, `already_confirmed`, `invalid_name`, `unit_not_listed`,
     *                   `invalid_price`, odmítnutí sazby z {@see PriceListItem::assertVatCode()},
     *                   `price_list_item_exists`, `correction_unchanged`
     */
    public function handle(ActionContext $context): array
    {
        $item = PriceListItem::lockForChange($context, $this->itemId, $this->expectedVersion);
        $item->assertCorrectable();
        $name = PriceListItem::assertName($this->name);
        $unit = PriceListItem::assertUnit($this->unit);
        PriceListItem::assertPrice($this->unitPrice);
        PriceListItem::assertVatCode($this->vatCode);
        if ($name === $item->name && $unit === $item->unit && $this->unitPrice === $item->unit_price && $this->vatCode === $item->vat_code) {
            throw new Rejection('correction_unchanged', 'Tohle položka už má.');
        }
        PriceListItem::assertUnique($context, $name, $unit, except: $item->id);

        $payload = [
            'renamed' => $name !== $item->name,
            'unit' => $unit->value,
            'previous_unit' => $item->unit->value,
            'unit_price' => $this->unitPrice,
            'previous_unit_price' => $item->unit_price,
            'vat_code' => $this->vatCode,
            'previous_vat_code' => $item->vat_code,
        ];
        $item->name = $name;
        $item->unit = $unit;
        $item->unit_price = $this->unitPrice;
        $item->vat_code = $this->vatCode;
        $item->save();
        $context->record(PriceListItemCorrected::class, $item->id, $payload);
        AggregateVersion::advance($item, $item->version);

        return ['item_id' => $item->id, 'version' => $item->version];
    }
}
