<?php

namespace App\Domain\PriceList;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\PriceList\Events\PriceListItemAdded;
use App\Domain\PriceList\Events\PriceListItemConfirmed;
use App\Domain\PriceList\Events\PriceListItemCorrected;
use App\Domain\PriceList\Events\PriceListItemEdited;
use App\Domain\PriceList\Events\PriceListItemPriceChanged;
use App\Domain\PriceList\Events\PriceListItemRetired;
use App\Domain\Proposals\Commands\ChangePriceListItemPrice\ChangePriceListItemPriceCommand;
use App\Domain\Proposals\Commands\ConfirmPriceListItem\ConfirmPriceListItemCommand;
use App\Domain\Proposals\Commands\ConfirmPriceListItems\ConfirmPriceListItemsCommand;
use App\Domain\Proposals\Commands\EditConfirmedPriceListItem\EditConfirmedPriceListItemCommand;
use App\Domain\Proposals\Commands\RetirePriceListItem\RetirePriceListItemCommand;
use App\Domain\Proposals\Commands\SetPriceBasis\SetPriceBasisCommand;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\Withdrawals\PhotoPrices\UnclearPhotoPricesWithdrawal;
use App\Domain\Proposals\Withdrawals\PriceBasis\PriceBasisWithdrawal;
use App\Domain\Proposals\Withdrawals\WithdrawalReasons;
use Illuminate\Support\ServiceProvider;

/**
 * Modul ceníku (CONTEXT: Ceník): typy událostí položky a odložené příkazy návrhů „Změň ceník“,
 * „Uložit do ceníku?“ (položka i všechny položky z fotky, #63), úpravy potvrzené položky, „Vyřadit z ceníku?“ (#525) a základu cen v ceníku (#526) s důvody stažení
 * karet se starým základem a karet z fotky s nejasnými cenami.
 */
final class PriceListServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PriceListItemAdded::class, PriceListItemConfirmed::class, PriceListItemCorrected::class, PriceListItemEdited::class, PriceListItemPriceChanged::class, PriceListItemRetired::class], EventsServiceProvider::TYPES);
        $this->app->tag([ChangePriceListItemPriceCommand::class, ConfirmPriceListItemCommand::class, ConfirmPriceListItemsCommand::class, EditConfirmedPriceListItemCommand::class, RetirePriceListItemCommand::class, SetPriceBasisCommand::class], ProposalsServiceProvider::COMMANDS);
        $this->app->tag([PriceBasisWithdrawal::class, UnclearPhotoPricesWithdrawal::class], WithdrawalReasons::TAG);
    }
}
