<?php

namespace App\Domain\CustomerPortal\Openings\Quotes;

use App\Domain\Events\EventType;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Domain\Quotes\Events\BelongsToQuote;

/**
 * Zákazník poprvé otevřel v portálu stránku s odeslanou nabídkou (#1538): „otevřel“ v logu nabídky, ze kterého čte
 * řemeslník i parťák, jestli nabídku zákazník viděl. Jen jednou za nabídku ({@see QuoteOpening}); `revision_id` je
 * poslední odeslaná verze, kterou stránka ukázala. Nese jen vazby a číslo verze, ne obsah stránky ani IP; kdo
 * otevřel, říká příčina události (zákazník přes odkaz).
 *
 * Smluvní čtení „zákazník viděl nejnovější verzi“: `opened.revision_no` se rovná `revision_no` posledního `quote.sent`
 * téže nabídky. Verze odeslaná po otevření novou událost nezaloží (předmětem je nabídka, jádro je společné s dokladem),
 * takže rozdíl čísel říká „viděl starší verzi, novou ne“.
 */
final class QuoteOpened implements EventType, LeavesRecordUnchanged, LinksAggregates
{
    use BelongsToQuote;

    public function name(): string
    {
        return 'quote.opened';
    }
}
