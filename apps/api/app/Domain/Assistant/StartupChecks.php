<?php

namespace App\Domain\Assistant;

use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\StartupCheck;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Domain\Assistant\Tools\TurnTools;
use App\Support\Console\MaintenanceCommands;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;

/**
 * Start aplikace (HTTP, worker, příkaz) odmítne režim, jehož přemýšlení nebo úsilí model
 * z konfigurace neumí, a katalog nástrojů, který se do rozpočtu schémat režimu nevejde (#345,
 * návrh §1.7). Vynechá jen údržbové příkazy frameworku, aby šla aplikace nainstalovat a opravit
 * ({@see MaintenanceCommands}). Volá se až po zavedení všech modulů ({@see AssistantServiceProvider::boot()}):
 * režimy potřebují registr kanálů. Kontroly úloh jiných modulů ({@see StartupCheck}) běží až po
 * kontrole konfigurace modelu, takže chybný ovladač nebo úsilí hlásí jako chybu konfigurace.
 */
final class StartupChecks
{
    /**
     * @param  Closure(): void  ...$modules  kontroly modulů, na které jádro odkazovat nesmí (registruje je service provider)
     */
    public static function run(Application $app, Closure ...$modules): void
    {
        if (MaintenanceCommands::running($app)) {
            return;
        }
        $app->make(TurnModes::class)->assertSupportedBy($app->make(Model::class));
        foreach ($modules as $check) {
            $check();
        }
        foreach ($app->tagged(StartupCheck::TAG) as $task) {
            if (! $task instanceof StartupCheck) {
                throw new \LogicException('Pod StartupCheck::TAG smí být jen StartupCheck.');
            }
            try {
                $task->assertSupported();
            } catch (ModelFailed|InvalidArgumentException $e) {
                throw new UnsupportedModeSettings($e->getMessage(), previous: $e);
            }
        }
        // Katalog ověří rozpočet schémat každého režimu už při sestavení.
        $app->make(TurnTools::class);
    }
}
