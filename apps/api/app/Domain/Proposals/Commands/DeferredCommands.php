<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Proposals\ProposalsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr odložených příkazů (pod {@see ProposalsServiceProvider::COMMANDS}).
 *
 * @extends NamedRegistry<DeferredCommand>
 */
final class DeferredCommands extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Odložený příkaz';
    }

    protected function type(): string
    {
        return DeferredCommand::class;
    }
}
