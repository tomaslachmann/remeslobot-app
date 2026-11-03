<?php

namespace App\Domain\BusinessRegister\Drivers;

use App\Support\Registry\NamedRegistry;

/**
 * Registr ovladačů registru firem podle jména.
 *
 * @extends NamedRegistry<BusinessRegisterDriver>
 */
final class BusinessRegisterDrivers extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Ovladač registru firem';
    }

    protected function type(): string
    {
        return BusinessRegisterDriver::class;
    }
}
