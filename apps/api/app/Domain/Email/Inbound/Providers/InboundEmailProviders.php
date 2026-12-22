<?php

namespace App\Domain\Email\Inbound\Providers;

use App\Support\Registry\NamedRegistry;

/**
 * Registr poskytovatelů příchozího e-mailu podle jména.
 *
 * @extends NamedRegistry<InboundEmailProvider>
 */
final class InboundEmailProviders extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Poskytovatel příchozího e-mailu';
    }

    protected function type(): string
    {
        return InboundEmailProvider::class;
    }
}
