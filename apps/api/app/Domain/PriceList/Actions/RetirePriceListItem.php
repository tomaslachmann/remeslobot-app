<?php

namespace App\Domain\PriceList\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\PriceList\Events\PriceListItemRetired;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Support\Json\CanonicalJson;

/**
 * Vyřadí položku z ceníku (#525, story #524 UC-5): stav, ne smazání (ADR 0038). Vyřazená položka nejde do kontextu
 * ani zákazníkovi a nepočítá se z ní (čtenáři berou jen potvrzené, {@see PriceListItem::confirmed()}); řádky nabídek
 * a dokladů, které na ni odkazují, drží svou cenu a odkaz dál platí. Stejný název a jednotku jde potom přidat znovu.
 *
 * Potvrzenou položku řemeslník vyřadí kartou s Face ID (zakladatel 25. 11. 2026), proto podpis zařízení jako změna
 * ceny. Vyřadit jde i nepotvrzenou, stejnou akcí s podpisem: jedna akce má jednu třídu rizika a vyřazení nepotvrzené
 * bez podpisu nikdo nerozhodl. Vrátit vyřazenou položku nejde: cesta zpět je přidat ji znovu (UC-5).
 *
 * TODO(#58): po povolení oblasti nerozhodnuto, proto bez `GrantReplacesSignature`.
 */
final readonly class RetirePriceListItem implements ConcernsNoCustomer, CustomerNever, ExpectsVersion, RequiresSignature, WithoutArea
{
    private function __construct(
        public string $itemId,
        public int $expectedVersion,
    ) {}

    /** Přímé vyřazení: zařízení podepisuje obsah akce. */
    public static function direct(string $itemId, int $expectedVersion): self
    {
        return new self($itemId, $expectedVersion);
    }

    /** @throws Rejection `not_a_member`, `item_retired` */
    public function handle(ActionContext $context): array
    {
        $item = PriceListItem::lockForChange($context, $this->itemId, $this->expectedVersion);
        $item->assertNotRetired();

        $previous = $item->state;
        $item->state = PriceListItemState::Retired;
        $item->save();
        $context->record(PriceListItemRetired::class, $item->id, ['previous_state' => $previous->value]);
        AggregateVersion::advance($item, $item->version);

        return ['item_id' => $item->id, 'version' => $item->version];
    }

    public function signedMessage(Actor $actor): string
    {
        return CanonicalJson::encode([
            'action' => 'retire_price_list_item',
            'company_id' => strtolower($actor->companyId ?? ''),
            'item_id' => strtolower($this->itemId),
            'expected_version' => $this->expectedVersion,
        ]);
    }
}
