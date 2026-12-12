<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceDraftFacts;
use App\Domain\Assistant\Tools\ToolOutcome;

/**
 * Výsledek `propose_invoice` bez věty s konceptem ({@see InvoiceDraftFacts}, #1509) pro testy, které hlídají jiné věty
 * výsledku; koncept s čísly položek a verzí hlídá `ProposeInvoiceRevisionTest`.
 */
final class InvoiceDraftText
{
    /** Text výsledku do věty s konceptem; v tahu i bez dovětku tahu („V tomto tahu…“). */
    public static function of(string $text): string
    {
        return explode("\n\n".InvoiceDraftFacts::PREFIX, explode("\n\nV tomto tahu", $text)[0])[0];
    }

    /** Výsledek přímého volání nástroje s textem bez věty s konceptem. */
    public static function outcome(ToolOutcome $outcome): ToolOutcome
    {
        return $outcome->saying(self::of($outcome->text));
    }
}
