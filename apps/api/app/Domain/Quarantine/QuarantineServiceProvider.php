<?php

namespace App\Domain\Quarantine;

use App\Support\Console\MaintenanceCommands;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Karanténa za portem {@see Quarantine}: v aplikaci model ({@see ModelQuarantine}). Start aplikace
 * (mimo údržbové příkazy) odmítne nastavení modelu karantény, které model neumí: jinak by každá
 * zpráva z mailu, SMS a sdílení tiše skončila jako nepřečtená.
 */
final class QuarantineServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Quarantine::class, ModelQuarantine::class);
    }

    public function boot(): void
    {
        $this->app->booted(function (Application $app): void {
            if (! MaintenanceCommands::running($app)) {
                $app->make(ModelQuarantine::class)->assertSupported();
            }
        });
    }
}
