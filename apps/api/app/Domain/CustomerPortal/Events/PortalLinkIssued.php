<?php

namespace App\Domain\CustomerPortal\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;

/** Příjemce dostal odkaz do portálu zakázky. Log nese jen vazby ({@see BelongsToPortalLink}). */
final class PortalLinkIssued implements EventType, LeavesRecordUnchanged, LinksAggregates
{
    use BelongsToPortalLink;

    public function name(): string
    {
        return 'portal_link.issued';
    }
}
