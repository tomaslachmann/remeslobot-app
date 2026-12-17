<?php

namespace App\Domain\CustomerPortal\Quotes\Steps\Decline;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\Quotes\Steps\AnsweredRevision;
use App\Domain\CustomerPortal\Steps\PortalStep;
use App\Domain\CustomerPortal\Steps\PortalStepInput;
use App\Domain\Quotes\Actions\DeclineQuote;

/**
 * „Odmítám“ u nabídky (#1542): zákazník odmítne odeslanou verzi, kterou stránka ukázala ({@see AnsweredRevision}),
 * s nepovinným důvodem z formuláře ({@see DeclineQuote}). Odmítnutí je bez kódu jako přijetí (rozhodnutí zakladatele
 * 4. 12. 2026): stačí odkaz. Potvrzovací dotaz je na stránce, krok sám je jeden. Co smí, hlídá akce (jen strana
 * z odkazu, nabídka čekající na odpověď a v platnosti). Událost `quote.declined` probudí myšlení (#1533), takže
 * řemeslník se to dozví od Báry.
 */
final readonly class DeclineStep implements PortalStep
{
    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return 'decline';
    }

    public function run(Actor $actor, PortalLink $link, PortalStepInput $input): ?Result
    {
        $revision = AnsweredRevision::of($link, $input->subject);
        if ($revision === null) {
            return null;
        }
        // Verze agregátu se nehlídá jako u přijetí: koncept nad odeslanou verzí odmítnutí nebrání, vazbu drží ID verze.
        $result = $this->actions->run($actor, new DeclineQuote($revision->quote_id, $input->subject, $input->reason), $input->key);

        return AnsweredRevision::conflictAsChanged($result);
    }
}
