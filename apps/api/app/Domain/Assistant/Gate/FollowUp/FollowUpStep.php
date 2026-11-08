<?php

namespace App\Domain\Assistant\Gate\FollowUp;

use App\Domain\Actions\Action;
use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\StepVerdict;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\TradesmanQuestionTool;

/**
 * Krok brány pro navazující tah (#731): tah jen předává, co řekl řemeslník, a vyřízené zprávy má jen
 * v historii. Smí číst, odpovědět a zeptat se řemeslníka; co něco mění (podržení, nová poptávka), odmítne,
 * aby z toho, co zákazník chtěl dřív, nevzniklo nic podruhé. Rozhoduje třída, kterou nástroj deklaruje, ne
 * jeho jméno: akce je zápis, povolená je jen otázka řemeslníkovi ({@see TradesmanQuestionTool}), poznámka ne.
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
        $tool = $call->tool();

        return ! is_a($tool->riskType(), Action::class, true) || $tool instanceof TradesmanQuestionTool || $this->journal->followUpOf($call->turn) === null
            ? StepVerdict::pass()
            : StepVerdict::reject(self::NOT_HERE);
    }
}
