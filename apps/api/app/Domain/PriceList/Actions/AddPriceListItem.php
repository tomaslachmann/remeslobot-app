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
use App\Domain\Units\Unit;
use App\Support\Database\TransactionLock;

/**
 * Přidá položku do ceníku jako nepotvrzenou, ať přišla odkudkoli: počítat a říkat se z ní dá, až
 * ji řemeslník potvrdí ({@see ConfirmPriceListItem}). Zakladatel k položce z rozhovoru: „Zapsat
 * a nechat potvrdit (Recommended)“. Nepotvrzená položka ven nic neříká, proto ji parťák
 * v rozhovoru s řemeslníkem zapíše rovnou; zákazník nikdy (CONTEXT: Třída rizika).
 *
 * Jednotka mimo seznam je odmítnutí `unit_not_listed` se seznamem, aby se řemeslník upřesnil;
 * kód ji nepřevádí (CONTEXT: Jednotka). Název a jednotka jsou ve firmě unikátní bez ohledu na stav
 * (zakladatel: „Název a jednotka unikátní (Recommended)“): přesná shoda, žádný výklad jazyka.
 *
 * Volnou položku z hotového bloku diktátu sem posílá `ItemSentence::writes()` s výchozí sazbou firmy, položku
 * z rozhovoru nástroj `add_price_list_item` (#1481) s původem `conversation`.
 * TODO(#525): unikát se zúží na nevyřazené položky.
 */
final readonly class AddPriceListItem implements Action, CustomerNever, FreeForUser
{
    /** Delší název by zbytečně plnil kontext modelu. */
    private const int NAME_LIMIT = 200;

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
        $name = trim($this->name);
        // Kontrola struktury, ne porozumění: název musí mít aspoň jedno písmeno nebo číslici.
        if (preg_match('/[\p{L}\p{N}]/u', $name) !== 1 || mb_strlen($name) > self::NAME_LIMIT) {
            throw new Rejection('invalid_name', 'Položka potřebuje název s písmenem nebo číslicí, nejvýš na '.self::NAME_LIMIT.' znaků.');
        }
        $unit = Unit::tryFrom($this->unit)
            ?? throw new Rejection('unit_not_listed', 'Tuhle jednotku v seznamu nemám. Kterou ze seznamu myslíš?', ['units' => Unit::values()]);
        PriceListItem::assertPrice($this->unitPrice);
        PriceListItem::assertVatCode($this->vatCode);

        // Zámek na název a jednotku: souběžný duplikát dostane odmítnutí, ne chybu unikátního indexu.
        TransactionLock::acquire('price_list_item', "{$context->companyId()}:{$unit->value}:{$name}");
        $existing = PriceListItem::query()->where('name', $name)->where('unit', $unit)->value('id');
        if ($existing !== null) {
            throw new Rejection('price_list_item_exists', 'Tuhle položku se stejnou jednotkou už v ceníku máš.', ['item_id' => $existing]);
        }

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
