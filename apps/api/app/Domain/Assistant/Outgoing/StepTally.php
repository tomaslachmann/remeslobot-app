<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\AttemptFailure;

/**
 * Pokusy z kroků tahu: provedená volání nástrojů `$tools`, která skončila chybou daného druhu, dohromady (kanál, který
 * sdílí víc nástrojů, má strop jeden). Krok druh uloží, takže
 * obnovený tah počítá stejně jako před pádem. Registr rozhodnutí brány se bere z kontejneru až při počítání (závisí
 * na nástrojích).
 */
final readonly class StepTally implements Tally
{
    /** @var list<string> */
    private array $tools;

    public function __construct(string ...$tools)
    {
        $this->tools = array_values($tools);
    }

    public function count(AssistantTurn $turn, AttemptFailure $failure): int
    {
        $steps = app(TurnJournal::class)->steps($turn);

        return array_sum(array_map(fn (string $tool): int => $steps->failedCalls($tool, app(GateDecisions::class), $failure), $this->tools));
    }
}
