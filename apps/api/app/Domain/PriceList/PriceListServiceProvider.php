<?php

namespace App\Domain\PriceList;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\PriceList\Events\PriceListItemAdded;
use App\Domain\PriceList\Events\PriceListItemConfirmed;
use App\Domain\PriceList\Events\PriceListItemPriceChanged;
use App\Domain\Proposals\Commands\ChangePriceListItemPrice\ChangePriceListItemPriceCommand;
use App\Domain\Proposals\ProposalsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul ceníku (CONTEXT: Ceník): typy událostí položky a odložený příkaz návrhu „Změň ceník“.
 */
final class PriceListServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PriceListItemAdded::class, PriceListItemConfirmed::class, PriceListItemPriceChanged::class], EventsServiceProvider::TYPES);
        $this->app->tag([ChangePriceListItemPriceCommand::class], ProposalsServiceProvider::COMMANDS);
    }
}
