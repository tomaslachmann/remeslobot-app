<?php

namespace App\Domain\CustomerPortal\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LinksAggregates;

/** Odkaz do portálu přestal platit: odvolal ho uživatel firmy. Log nese jen vazby ({@see BelongsToPortalLink}). */
final class PortalLinkRevoked implements EventType, LinksAggregates
{
    use BelongsToPortalLink;

    public function name(): string
    {
        return 'portal_link.revoked';
    }
}
