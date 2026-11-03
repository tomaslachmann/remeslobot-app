<?php

namespace App\Domain\Rooms\Outbound\Rechecks;

use App\Support\Registry\NamedRegistry;

/**
 * Registr přeověření zahajovaných zpráv.
 *
 * @extends NamedRegistry<Recheck>
 */
final class Rechecks extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Přeověření zprávy';
    }

    protected function type(): string
    {
        return Recheck::class;
    }
}
