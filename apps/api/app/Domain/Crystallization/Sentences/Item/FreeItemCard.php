<?php

namespace App\Domain\Crystallization\Sentences\Item;

use App\Domain\Actions\Result;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;

/**
 * Karta „Uložit do ceníku?“ k volné položce řádku diktátu (#1482) z výsledku jejího zápisu do ceníku.
 * Nová položka dostane kartu s výchozí sazbou, se kterou se zapsala. Položka se stejným názvem
 * a jednotkou už v ceníku (`price_list_item_exists`) dostane kartu na sebe jen tehdy, když je pořád
 * nepotvrzená a má stejnou cenu, jinak by nepotvrzená zůstala navždy (rozhodnutí orchestrátora,
 * shodně s #1481); potvrzená nebo s jinou cenou kartu nemá. Čte ve firmě z kontextu.
 */
final readonly class FreeItemCard
{
    public function __construct(private string $rowId, private int $unitPrice, private ?string $vatCode) {}

    public function __invoke(Result $written): ?BlockProposal
    {
        ['item_id' => $itemId, 'version' => $version] = $written->data + ['item_id' => null, 'version' => null];
        if ($written->ok() && is_string($itemId) && is_int($version)) {
            return $this->card($itemId, $version, $this->vatCode);
        }
        $existing = ! $written->ok() && $written->rejectionCode('rejected') === 'price_list_item_exists' && is_string($itemId)
            ? PriceListItem::query()->find($itemId)
            : null;

        return $existing !== null && $existing->state === PriceListItemState::Unconfirmed && $existing->unit_price === $this->unitPrice
            ? $this->card($existing->id, $existing->version, $existing->vat_code)
            : null;
    }

    private function card(string $itemId, int $version, ?string $vatCode): BlockProposal
    {
        return new BlockProposal($this->rowId, ConfirmPriceListItemCommand::NAME, [
            'item_id' => $itemId,
            'expected_version' => $version,
            'vat_code' => $vatCode,
        ]);
    }
}
