<?php

namespace App\Domain\Drawer\Sections;

use App\Domain\Drawer\DrawerServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr přihrádek šuplíku (pod {@see DrawerServiceProvider::SECTIONS}). Pořadí přihrádek je
 * pořadí registrace a nikdy se samo nemění (vize 5.7): {@see all()} je vrací tak, jak je
 * provider zaregistroval, nic je neřadí podle dat, času ani podle toho, co parťák považuje za
 * důležité.
 *
 * @extends NamedRegistry<Section>
 */
final class Sections extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Přihrádka';
    }

    protected function type(): string
    {
        return Section::class;
    }
}
