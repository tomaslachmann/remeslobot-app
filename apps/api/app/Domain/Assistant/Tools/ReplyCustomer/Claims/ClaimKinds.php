<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů tvrzení (pod {@see AssistantServiceProvider::CLAIM_KINDS}).
 *
 * @extends NamedRegistry<ClaimKind>
 */
final class ClaimKinds extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Druh tvrzení';
    }

    protected function type(): string
    {
        return ClaimKind::class;
    }
}
