<?php

namespace App\Domain\Assistant;

use App\Domain\Ai\Model;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceModel;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\TurnTools;
use App\Support\Console\MaintenanceCommands;
use Illuminate\Contracts\Foundation\Application;

/**
 * Start aplikace (HTTP, worker, příkaz) odmítne režim, jehož přemýšlení nebo úsilí model
 * z konfigurace neumí, a katalog nástrojů, který se do rozpočtu schémat režimu nevejde (#345,
 * návrh §1.7). Vynechá jen údržbové příkazy frameworku, aby šla aplikace nainstalovat a opravit
 * ({@see MaintenanceCommands}). Volá se až po zavedení všech modulů ({@see AssistantServiceProvider::boot()}):
 * režimy potřebují registr kanálů.
 */
final class StartupChecks
{
    public static function run(Application $app): void
    {
        if (MaintenanceCommands::running($app)) {
            return;
        }
        $app->make(TurnModes::class)->assertSupportedBy($app->make(Model::class));
        $app->make(ChangeSentenceModel::class)->assertSupported();
        // Katalog ověří rozpočet schémat každého režimu už při sestavení.
        $app->make(TurnTools::class);
    }
}
