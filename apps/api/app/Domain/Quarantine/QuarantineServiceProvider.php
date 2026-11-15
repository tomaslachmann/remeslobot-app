<?php

namespace App\Domain\Quarantine;

use App\Domain\Ai\ModelFailed;
use App\Support\Console\MaintenanceCommands;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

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
                self::assertSupported($app->make(ModelQuarantine::class));
            }
        });
    }

    /**
     * Hláška pojmenuje karanténu a její proměnné, ať provozní ví, kterou úlohu opravit.
     *
     * @throws ModelFailed
     */
    private static function assertSupported(ModelQuarantine $quarantine): void
    {
        try {
            $quarantine->assertSupported();
        } catch (ModelFailed|InvalidArgumentException $e) {
            throw ModelFailed::because("Karanténa: {$e->getMessage()} Změňte AI_QUARANTINE_MODEL, AI_QUARANTINE_THINKING nebo AI_QUARANTINE_EFFORT, s tímhle nastavením by každá zpráva z mailu, SMS a sdílení zůstala nepřečtená.", $e);
        }
    }
}
