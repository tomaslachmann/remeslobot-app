<?php

namespace App\Domain\PriceList\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\PriceList\Events\PriceListItemRetired;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;

/**
 * Vyřadí nepotvrzenou položku z karty položek z fotky (#63, zakladatel 22. 12. 2026: jednotlivé jdou před potvrzením
 * vyřadit nebo opravit větou). Bez podpisu: položka ještě neplatí a řemeslník podepíše až zbytek seznamu. Potvrzenou
 * odmítne, tu vyřadí jen {@see RetirePriceListItem} s podpisem. Bez očekávané verze: položku zamyká a mění jen stav.
 */
final readonly class DiscardPriceListItem implements Action, CustomerNever, FreeForUser
{
    public function __construct(public string $itemId) {}

    /** @throws Rejection `item_retired`, `already_confirmed` */
    public function handle(ActionContext $context): array
    {
        $item = LockedAggregate::find(PriceListItem::class, $this->itemId);
        $item->assertCorrectable();
        $previous = $item->state;
        $item->state = PriceListItemState::Retired;
        $item->save();
        $context->record(PriceListItemRetired::class, $item->id, ['previous_state' => $previous->value]);
        AggregateVersion::advance($item, $item->version);

        return ['item_id' => $item->id, 'version' => $item->version];
    }
}
