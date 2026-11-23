<?php

namespace App\Domain\Costs;

use App\Domain\Ai\StartupCheck;
use App\Domain\Costs\Events\CostRecorded;
use App\Domain\Costs\Receipts\ReceiptReader;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul nákladů (CONTEXT: Náklad, Účtenka; #504): typ události nákladu a kontrola modelu čtení
 * účtenek při startu ({@see StartupCheck}): s nastavením, které model neumí, by každá fotka účtenky
 * skončila jako nepřečtená.
 */
final class CostsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([CostRecorded::class], EventsServiceProvider::TYPES);
        $this->app->tag([ReceiptReader::class], StartupCheck::TAG);
    }
}
