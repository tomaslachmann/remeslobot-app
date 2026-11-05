<?php

namespace Tests\Fixtures\Arch\NestedRegistry;

use Tests\Fixtures\Arch\NestedRegistry\Vat\Modes\Sample\SampleModule;

/** Jádro, které odkazuje na třídu modulu ve vnořeném registru (test {@see RegistryModules}). */
final class Core
{
    public function module(): SampleModule
    {
        return new SampleModule;
    }
}
