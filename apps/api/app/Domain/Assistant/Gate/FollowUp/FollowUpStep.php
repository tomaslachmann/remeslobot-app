<?php

namespace App\Domain\Assistant\Gate\FollowUp;

use App\Domain\Actions\Action;
use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\StepVerdict;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Proposals\Actions\RaiseProposal;

/**
 * Krok brány pro navazující tah (#731): tah jen předává, co řekl řemeslník, a vyřízené zprávy má jen
 * v historii. Smí číst, odpovědět a zeptat se řemeslníka; co něco mění (podržení, nová poptávka), odmítne,
 * aby z toho, co zákazník chtěl dřív, nevzniklo nic podruhé. Rozhoduje typ, na kterém nástroj deklaruje
 * třídu rizika, ne jméno nástroje: akce je zápis, jediná povolená je otázka řemeslníkovi.
 */
final readonly class FollowUpStep implements GateStep
{
    public const string NOT_HERE = 'Tady jen předáváš, co řekl řemeslník, nic nedrž ani nezakládej. Odpověz zákazníkovi, nebo se zeptej řemeslníka.';

    public function __construct(private TurnJournal $journal) {}

    public function name(): string
    {
        return 'follow_up';
    }

    public function decide(GateCall $call): StepVerdict
    {
        $risk = $call->tool()->riskType();

        return ! is_a($risk, Action::class, true) || $risk === RaiseProposal::class || $this->journal->followUpOf($call->turn) === null
            ? StepVerdict::pass()
            : StepVerdict::reject(self::NOT_HERE);
    }
}
