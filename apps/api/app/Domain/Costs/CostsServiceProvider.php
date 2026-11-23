<?php

namespace App\Domain\Costs;

use App\Domain\Costs\Events\CostRecorded;
use App\Domain\Costs\Receipts\ReceiptReader;
use App\Domain\Events\EventsServiceProvider;
use App\Support\Console\MaintenanceCommands;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Modul nákladů (CONTEXT: Náklad, Účtenka; #504): typ události nákladu. Start aplikace (mimo údržbové
 * příkazy) odmítne nastavení modelu čtení účtenek, které model neumí: jinak by každá fotka účtenky
 * skončila jako nepřečtená.
 */
final class CostsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([CostRecorded::class], EventsServiceProvider::TYPES);
    }

    public function boot(): void
    {
        $this->app->booted(function (Application $app): void {
            if (! MaintenanceCommands::running($app)) {
                $app->make(ReceiptReader::class)->assertSupported();
            }
        });
    }
}
