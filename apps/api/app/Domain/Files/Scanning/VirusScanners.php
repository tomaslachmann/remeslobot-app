<?php

namespace App\Domain\Files\Scanning;

use App\Support\Registry\NamedRegistry;

/**
 * Registr adaptérů kontroly virů podle jména.
 *
 * @extends NamedRegistry<VirusScanner>
 */
final class VirusScanners extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Kontrola virů';
    }

    protected function type(): string
    {
        return VirusScanner::class;
    }
}
