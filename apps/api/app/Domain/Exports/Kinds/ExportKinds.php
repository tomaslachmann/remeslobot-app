<?php

namespace App\Domain\Exports\Kinds;

use App\Domain\Exports\ExportsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů exportu (pod {@see ExportsServiceProvider::KINDS}).
 *
 * @extends NamedRegistry<ExportKind>
 */
final class ExportKinds extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Druh exportu';
    }

    protected function type(): string
    {
        return ExportKind::class;
    }
}
