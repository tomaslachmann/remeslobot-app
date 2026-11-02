<?php

namespace App\Domain\Proposals\FollowUps;

use App\Domain\Proposals\ProposalsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr navazujících kroků (pod {@see ProposalsServiceProvider::FOLLOW_UPS}).
 *
 * @extends NamedRegistry<FollowUp>
 */
final class FollowUps extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Navazující krok';
    }

    protected function type(): string
    {
        return FollowUp::class;
    }
}
