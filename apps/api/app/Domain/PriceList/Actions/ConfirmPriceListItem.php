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
use App\Domain\PriceList\Events\PriceListItemConfirmed;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Support\Json\CanonicalJson;

/**
 * Řemeslník položku potvrdil: od té chvíle je v ceníku a parťák z ní smí počítat. Je to změna
 * ceníku, proto podpis zařízení; jinak by přidání a nepodepsané potvrzení obešlo podepsanou změnu
 * ceny. Podpis se váže na verzi, kterou řemeslník viděl, takže platí jen pro tu cenu. Sazba se
 * kontroluje znovu: firma se od přidání mohla stát plátcem.
 *
 * TODO(#275): dokud není ověření podpisu, `RejectAllSignatures` všechno odmítne.
 * TODO(#58): po povolení oblasti nerozhodnuto, proto bez `GrantReplacesSignature`.
 */
final readonly class ConfirmPriceListItem implements ConcernsNoCustomer, CustomerNever, ExpectsVersion, RequiresSignature
{
    public function __construct(
        public string $itemId,
        public int $expectedVersion,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $item = PriceListItem::lockForChange($context, $this->itemId, $this->expectedVersion);
        if ($item->state === PriceListItemState::Confirmed) {
            throw new Rejection('already_confirmed', 'Položka už je potvrzená.');
        }
        PriceListItem::assertVatCode($item->vat_code);

        $item->state = PriceListItemState::Confirmed;
        $item->save();
        $context->record(PriceListItemConfirmed::class, $item->id, ['unit_price' => $item->unit_price]);
        AggregateVersion::advance($item, $item->version);

        return ['item_id' => $item->id, 'version' => $item->version];
    }

    public function signedMessage(Actor $actor): string
    {
        return CanonicalJson::encode([
            'action' => 'confirm_price_list_item',
            'company_id' => strtolower($actor->companyId ?? ''),
            'item_id' => strtolower($this->itemId),
            'expected_version' => $this->expectedVersion,
        ]);
    }
}
