<?php

namespace App\Domain\Exports\Parts;

use App\Domain\Exports\ExportsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr částí exportu (pod {@see ExportsServiceProvider::PARTS}); archiv se skládá v pořadí registrace.
 *
 * @extends NamedRegistry<ExportPart>
 */
final class ExportParts extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Část exportu';
    }

    protected function type(): string
    {
        return ExportPart::class;
    }
}
