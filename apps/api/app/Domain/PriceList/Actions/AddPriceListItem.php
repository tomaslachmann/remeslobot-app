<?php

namespace App\Domain\PriceList\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\PriceList\Events\PriceListItemAdded;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\PriceListItemState;

/**
 * Přidá položku do ceníku jako nepotvrzenou, ať přišla odkudkoli: počítat a říkat se z ní dá, až
 * ji řemeslník potvrdí ({@see ConfirmPriceListItem}). Zakladatel k položce z rozhovoru: „Zapsat
 * a nechat potvrdit (Recommended)“. Nepotvrzená položka ven nic neříká, proto ji parťák
 * v rozhovoru s řemeslníkem zapíše rovnou; zákazník nikdy (CONTEXT: Třída rizika).
 *
 * Jednotka mimo seznam je odmítnutí `unit_not_listed` se seznamem, aby se řemeslník upřesnil;
 * kód ji nepřevádí (CONTEXT: Jednotka). Název a jednotka jsou ve firmě unikátní mezi nevyřazenými položkami
 * ({@see PriceListItem::assertUnique()}).
 *
 * Volnou položku z hotového bloku diktátu sem posílá `ItemSentence::writes()` s výchozí sazbou firmy, položku
 * z rozhovoru nástroj `add_price_list_item` (#1481) s původem `conversation`.
 */
final readonly class AddPriceListItem implements Action, CustomerNever, FreeForUser
{
    public function __construct(
        public string $name,
        public string $unit,
        public int $unitPrice,
        public ?string $vatCode,
        public PriceListItemOrigin $origin,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $name = PriceListItem::assertName($this->name);
        $unit = PriceListItem::assertUnit($this->unit);
        PriceListItem::assertPrice($this->unitPrice);
        PriceListItem::assertVatCode($this->vatCode);
        PriceListItem::assertUnique($context, $name, $unit);

        $item = PriceListItem::query()->create([
            'name' => $name,
            'unit' => $unit,
            'unit_price' => $this->unitPrice,
            'currency' => 'CZK',
            'vat_code' => $this->vatCode,
            'state' => PriceListItemState::Unconfirmed,
            'origin' => $this->origin,
        ]);
        $context->record(PriceListItemAdded::class, $item->id, [
            'unit' => $unit->value,
            'unit_price' => $this->unitPrice,
            'vat_code' => $this->vatCode,
            'origin' => $this->origin->value,
        ]);

        return ['item_id' => $item->id, 'version' => 1];
    }
}
