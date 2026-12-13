<?php

namespace App\Domain\Email\Drivers;

use App\Support\Registry\NamedRegistry;

/**
 * Registr ovladačů e-mailu podle jména.
 *
 * @extends NamedRegistry<EmailDriver>
 */
final class EmailDrivers extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Ovladač e-mailu';
    }

    protected function type(): string
    {
        return EmailDriver::class;
    }
}
