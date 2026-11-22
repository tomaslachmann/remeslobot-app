<?php

namespace App\Domain\CustomerPortal\Appointments\Steps;

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Support\Time\TimeRange;

/**
 * Co krok dostane z formuláře a ze zakázky odkazu: klíč idempotence, verzi termínu z vykreslené
 * stránky, vybraný čas (`null` = formulář čas nenese, nebo ho nešlo přečíst) a jestli má zakázka
 * živý termín (čeká nebo je domluvený).
 */
final readonly class PortalStepInput
{
    /** Krok, který potřebuje čas, ho nedostal. */
    public const string INVALID_TIMES = 'invalid_times';

    public function __construct(
        public string $key,
        public int $version,
        public ?TimeRange $during,
        public bool $jobHasLiveAppointment,
    ) {}

    /** Krok se neprovede: odmítnutí s kódem, podle kterého stránka vybere text pro zákazníka. */
    public static function rejected(string $code, string $reason): Result
    {
        return new Result(Outcome::Rejected, null, ['code' => $code], $reason);
    }
}
