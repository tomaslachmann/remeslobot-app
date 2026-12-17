<?php

namespace App\Domain\Assistant\Tools\ChangePriceListItemPrice;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Proposals\Commands\ChangePriceListItemPrice\ChangePriceListItemPriceCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Karta „Změnit v ceníku…?“ s novou cenou potvrzené položky z rozhovoru: jediná cesta změny ceny z nástrojů Báry.
 * Řemeslník ji dostane z `edit_price_list_item` (nástroj na entitu, rozhodnutí 9. 12. 2026, review #2108 S2), Hlídač
 * z `change_price_list_item_price` (#1224); příkaz, podpis i text karty jsou tytéž ({@see ChangePriceListItemPriceCommand}).
 */
final readonly class PriceChangeProposal
{
    public function __construct(private ChangePriceListItemPriceCommand $change) {}

    /**
     * Karta změny ceny položky `$item` na `$price` (haléře) na subjektu `$subject`. Volá se ve firmě tahu.
     *
     * @throws Rejection odmítnutí příkazu, mimo jiné `price_unchanged`, `stale_version`, vyřazená položka
     */
    public function of(PriceListItem $item, int $price, SubjectRef $subject): Deferral
    {
        $input = ['item_id' => $item->id, 'expected_version' => $item->version, 'unit_price' => $price, 'origin' => PriceListItemOrigin::Conversation->value];
        $this->change->validate($input, $subject);

        return new Deferral($subject, (string) $this->change->text($input), new CommandCall(ChangePriceListItemPriceCommand::NAME, $input));
    }
}
