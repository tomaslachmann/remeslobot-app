<?php

namespace App\Domain\PriceList\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\PriceList\Events\PriceListItemPriceChanged;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Support\Json\CanonicalJson;

/**
 * Nová cena položky s původem; stará zůstává v logu událostí. Stav položky se nemění: nepotvrzená
 * tím potvrzená nebude. Řečenou cenu tahle akce sama nikdy nepřepíše: z diktátu sem vede jen
 * návrh „Změň ceník“, který řemeslník potvrdí podpisem (#107, příkaz `change_price_list_item_price`).
 *
 * Podepisuje se vlastní obsah akce. Akce ze schváleného návrhu nese zprávu, kterou zařízení
 * podepsalo při souhlasu (`$approvedMessage`, obsah je v otisku návrhu).
 *
 * TODO(#99): co s blokem, který počítal starou cenou. Jiné dopady na rozpracované nabídky
 * a doklady zakladatel nerozhodl, akce na ně nesahá.
 * TODO(#275): dokud není ověření podpisu, `RejectAllSignatures` všechno odmítne.
 * TODO(#58): po povolení oblasti nerozhodnuto, proto bez `GrantReplacesSignature`.
 */
final readonly class ChangePriceListItemPrice implements ConcernsNoCustomer, CustomerNever, ExpectsVersion, RequiresSignature
{
    public function __construct(
        public string $itemId,
        public int $expectedVersion,
        public int $unitPrice,
        public PriceListItemOrigin $origin,
        public ?string $approvedMessage = null,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $item = LockedAggregate::find(PriceListItem::class, $this->itemId);
        AggregateVersion::expect($item, $this->expectedVersion);
        PriceListItem::assertPrice($this->unitPrice);
        if ($item->unit_price === $this->unitPrice) {
            throw new Rejection('price_unchanged', 'Tuhle cenu položka už má.');
        }

        $payload = [
            'unit_price' => $this->unitPrice,
            'previous_unit_price' => $item->unit_price,
            'origin' => $this->origin->value,
            'previous_origin' => $item->origin->value,
        ];
        $item->unit_price = $this->unitPrice;
        $item->origin = $this->origin;
        $item->save();
        $context->record(PriceListItemPriceChanged::class, $item->id, $payload);
        AggregateVersion::advance($item, $item->version);

        return ['item_id' => $item->id, 'version' => $item->version, 'unit_price' => $item->unit_price];
    }

    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage ?? CanonicalJson::encode([
            'action' => 'change_price_list_item_price',
            'company_id' => strtolower($actor->companyId ?? ''),
            'item_id' => strtolower($this->itemId),
            'expected_version' => $this->expectedVersion,
            'unit_price' => $this->unitPrice,
            'origin' => $this->origin->value,
        ]);
    }
}
