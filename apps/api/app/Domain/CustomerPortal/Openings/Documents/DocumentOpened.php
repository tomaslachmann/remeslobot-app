<?php

namespace App\Domain\CustomerPortal\Openings\Documents;

use App\Domain\Documents\Events\BelongsToDocument;
use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;

/**
 * Zákazník poprvé otevřel v portálu stránku s vystaveným dokladem (#278): „otevřel“ v logu dokladu, ze kterého čte
 * příběh dokladu (#1511). Jen jednou za doklad ({@see DocumentOpening}). Nese jen vazby dokladu, ne obsah stránky ani
 * IP; kdo otevřel, říká příčina události (zákazník přes odkaz).
 */
final class DocumentOpened implements EventType, LeavesRecordUnchanged, LinksAggregates
{
    use BelongsToDocument;

    public function name(): string
    {
        return 'document.opened';
    }
}
