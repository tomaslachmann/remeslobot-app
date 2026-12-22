<?php

namespace Tests\Fixtures\Arch\NestedRegistry;

use Tests\Fixtures\Arch\NestedRegistry\Vat\Modes\Sample\SampleModule;
use Tests\Fixtures\Arch\NestedRegistry\Vat\Modes\Sample\SecondModule;

/** Jádro, které odkazuje na třídu modulu ve vnořeném registru (test {@see RegistryModules}). */
final class Core
{
    public function module(): SampleModule
    {
        return new SampleModule;
    }

    public function second(): SecondModule
    {
        return new SecondModule;
    }
}
