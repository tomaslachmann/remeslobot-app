<?php

namespace App\Domain\Sms\Drivers;

use App\Support\Registry\NamedRegistry;

/**
 * Registr ovladačů SMS podle jména.
 *
 * @extends NamedRegistry<SmsDriver>
 */
final class SmsDrivers extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Ovladač SMS';
    }

    protected function type(): string
    {
        return SmsDriver::class;
    }
}
