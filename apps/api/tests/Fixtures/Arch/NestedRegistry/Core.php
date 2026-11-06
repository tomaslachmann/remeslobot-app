<?php

namespace Tests\Fixtures\Arch\NestedRegistry;

use Tests\Fixtures\Arch\NestedRegistry\Vat\Modes\Sample\SampleModule;
use Tests\Fixtures\Arch\NestedRegistry\Vat\Modes\Sample\SecondModule;

/** Jádro, které odkazuje na třídu modulu ve vnořeném registru (test {@see RegistryModules}). */
final class Core
{
    // Pint skupinové importy rozepisuje. Ve vzorku zdrojového kódu zůstane skupina zachovaná.
    public const string GROUPED_IMPORT = <<<'PHP'
        use Tests\Fixtures\Arch\NestedRegistry\Vat\Modes\Sample\{SampleModule, SecondModule};
        PHP;

    public function module(): SampleModule
    {
        return new SampleModule;
    }

    public function second(): SecondModule
    {
        return new SecondModule;
    }
}
