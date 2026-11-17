<?php

namespace App\Domain\Rooms\Outbound\Limits;

use App\Support\Registry\NamedRegistry;

/**
 * Registr stropů odchozích zpráv.
 *
 * @extends NamedRegistry<OutboundLimit>
 */
final class OutboundLimits extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Strop odchozích zpráv';
    }

    protected function type(): string
    {
        return OutboundLimit::class;
    }
}
