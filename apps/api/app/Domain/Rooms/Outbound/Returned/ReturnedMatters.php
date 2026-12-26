<?php

namespace App\Domain\Rooms\Outbound\Returned;

use App\Support\Registry\NamedRegistry;

/**
 * Registr věcí, u kterých se po vrácené změně řeší zpráva, která kvůli ní neodešla.
 *
 * @extends NamedRegistry<ReturnedMatter>
 */
final class ReturnedMatters extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Vrácená věc';
    }

    protected function type(): string
    {
        return ReturnedMatter::class;
    }
}
