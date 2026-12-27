<?php

namespace App\Domain\PriceList\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\PriceList\Events\PriceListItemCorrected;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\PriceList\Revision\PriceListItemRevision;

/**
 * Opraví nepotvrzenou položku (#525, story #524 UC-5): název, jednotku, cenu a sazbu naráz, vstup je celá nová
 * podoba položky a `$origin` je původ ceny, pokud ji oprava mění (řečená řemeslníkem, nebo přepočtená z dokladu). Kontroly jsou stejné jako u přidání ({@see AddPriceListItem}, {@see PriceListItemRevision});
 * položka zůstává nepotvrzená a pak ji řemeslník potvrdí jako novou. Nepotvrzená položka ven nic neříká, proto ji parťák na pokyn řemeslníka opraví
 * sama bez podpisu (zakladatel 25. 11. 2026: „nepotvrzenou položku Bára opraví sama“), jako přidání. Opraví i
 * sazbu položky, kterou po změně plátcovství nejde potvrdit.
 *
 * Potvrzenou položku oprava nemění (`already_confirmed`): tu upraví s podpisem {@see EditConfirmedPriceListItem},
 * cenu {@see ChangePriceListItemPrice}.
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
        public PriceListItemOrigin $origin,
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
        $revision = PriceListItemRevision::of($this->name, $this->unit, $this->unitPrice, $this->vatCode);
        if (! $revision->changes($item)) {
            throw new Rejection('correction_unchanged', 'Tohle položka už má.');
        }
        $revision->apply($context, $item, PriceListItemCorrected::class, $this->origin);

        return ['item_id' => $item->id, 'version' => $item->version];
    }
}
