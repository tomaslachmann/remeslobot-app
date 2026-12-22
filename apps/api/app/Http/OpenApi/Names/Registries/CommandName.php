<?php

namespace App\Http\OpenApi\Names\Registries;

use App\Domain\Proposals\Commands\DeferredCommands;
use App\Http\OpenApi\Names\RegistryNames;

/**
 * Jméno odloženého příkazu z registru {@see DeferredCommands} (`payload.command.type` karty schválení, #1979).
 * Pole samo zůstává v kontraktu řetězec, protože novější server může poslat příkaz, který aplikace nezná; výčet je
 * samostatné schéma `CommandName` a mobil jím typuje příkazy, kterým rozumí.
 */
final class CommandName implements RegistryNames
{
    public static function names(): array
    {
        return app(DeferredCommands::class)->names();
    }
}
