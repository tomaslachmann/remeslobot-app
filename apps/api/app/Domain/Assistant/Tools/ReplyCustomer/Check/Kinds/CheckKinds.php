<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Check\Kinds;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů kontroly (pod {@see AssistantServiceProvider::CHECK_KINDS}).
 *
 * @extends NamedRegistry<CheckKind>
 */
final class CheckKinds extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Druh kontroly';
    }

    protected function type(): string
    {
        return CheckKind::class;
    }
}
