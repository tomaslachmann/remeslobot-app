<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\ProposalsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů návrhů (pod {@see ProposalsServiceProvider::TYPES}).
 *
 * @extends NamedRegistry<ProposalType>
 */
final class ProposalTypes extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Druh návrhu';
    }

    protected function type(): string
    {
        return ProposalType::class;
    }
}
