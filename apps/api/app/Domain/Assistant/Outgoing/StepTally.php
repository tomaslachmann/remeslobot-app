<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\AttemptFailure;

/**
 * Pokusy z kroků tahu: provedená volání nástroje `$tool`, která skončila chybou daného druhu. Krok druh uloží, takže
 * obnovený tah počítá stejně jako před pádem. Registr rozhodnutí brány se bere z kontejneru až při počítání (závisí
 * na nástrojích).
 */
final readonly class StepTally implements Tally
{
    public function __construct(private string $tool) {}

    public function count(AssistantTurn $turn, AttemptFailure $failure): int
    {
        return app(TurnJournal::class)->steps($turn)->failedCalls($this->tool, app(GateDecisions::class), $failure);
    }
}
