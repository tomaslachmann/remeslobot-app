<?php

namespace App\Domain\Assistant\Handoff\DoneWrites\Remember;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Handoff\DoneWrites\WriteSummary;
use App\Domain\Assistant\Tools\Remember\RememberTool;

/**
 * Zapamatovaná věc (`remember`) na kartě předání. Text vzpomínky se sem nečte: paměť se čte jen přes čtečku podle
 * okruhu posluchače (`MemoryReadBoundaryTest`) a vzpomínka o penězích nepatří na kartu, takže věta je obecná.
 */
final readonly class RememberSummary implements WriteSummary
{
    public function name(): string
    {
        return RememberTool::NAME;
    }

    public function sentence(Result $result, AssistantTurn $turn): ?string
    {
        return isset($result->data['memory_id']) ? 'Jedna věc je zapamatovaná.' : null;
    }
}
