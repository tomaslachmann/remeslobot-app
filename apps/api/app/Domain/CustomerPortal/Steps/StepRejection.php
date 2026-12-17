<?php

namespace App\Domain\CustomerPortal\Steps;

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;

/**
 * Krok, který se neprovede ještě před akcí: odmítnutí s kódem, podle kterého stránka
 * vybere text pro zákazníka (`lang/cs/portal.php`). Důvod je jen pro záznam, zákazník ho nevidí.
 */
final class StepRejection
{
    /** Krok, který potřebuje čas, ho nedostal, nebo ho nešlo přečíst. */
    public const string INVALID_TIMES = 'invalid_times';

    /** Text kroku (dotaz) chybí po ořezu, je příliš dlouhý, nebo ho nešlo přečíst. */
    public const string INVALID_TEXT = 'invalid_text';

    /** Nepovinný důvod kroku (odmítnutí nabídky) je příliš dlouhý pro formulář, nebo ho nešlo přečíst. */
    public const string INVALID_REASON = 'invalid_reason';

    public static function of(string $code, string $reason): Result
    {
        return new Result(Outcome::Rejected, null, ['code' => $code], $reason);
    }
}
