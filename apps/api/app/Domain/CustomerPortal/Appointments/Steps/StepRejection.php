<?php

namespace App\Domain\CustomerPortal\Appointments\Steps;

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;

/**
 * Krok s termínem, který se neprovede ještě před akcí: odmítnutí s kódem, podle kterého stránka
 * vybere text pro zákazníka (`lang/cs/portal.php`). Důvod je jen pro záznam, zákazník ho nevidí.
 */
final class StepRejection
{
    /** Krok, který potřebuje čas, ho nedostal, nebo ho nešlo přečíst. */
    public const string INVALID_TIMES = 'invalid_times';

    public static function of(string $code, string $reason): Result
    {
        return new Result(Outcome::Rejected, null, ['code' => $code], $reason);
    }
}
