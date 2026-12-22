<?php

namespace App\Http\OpenApi\Names\Registries;

use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Http\OpenApi\Names\RegistryNames;

/**
 * Jméno kroku řetězu ({@see ChainCommand}, `steps[].type` ve vstupu příkazu `chain`, #1979): odložené příkazy
 * z registru {@see DeferredCommands}, které se ke kroku hlásí ({@see ChainableCommand}). Vstup příkazu je v kontraktu
 * volný JSON, proto je výčet samostatné schéma `ChainStepName` a mobil jím typuje registr kroků, kterým rozumí.
 */
final class ChainStepName implements RegistryNames
{
    public static function names(): array
    {
        $steps = array_filter(app(DeferredCommands::class)->all(), fn (DeferredCommand $command): bool => $command instanceof ChainableCommand);

        return array_values(array_map(fn (DeferredCommand $command): string => $command->name(), $steps));
    }
}
