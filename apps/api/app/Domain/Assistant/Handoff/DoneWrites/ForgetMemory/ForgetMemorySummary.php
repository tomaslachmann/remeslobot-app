<?php

namespace App\Domain\Assistant\Handoff\DoneWrites\ForgetMemory;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Handoff\DoneWrites\WriteSummary;
use App\Domain\Assistant\Tools\ForgetMemory\ForgetMemoryTool;

/** Zapomenutá věc (`forget_memory`) na kartě předání. Text vzpomínky se při zapomenutí maže, takže věta je obecná. */
final readonly class ForgetMemorySummary implements WriteSummary
{
    public function name(): string
    {
        return ForgetMemoryTool::NAME;
    }

    public function sentence(Result $result, AssistantTurn $turn): ?string
    {
        return isset($result->data['memory_id']) ? 'Jedna vzpomínka je zapomenutá.' : null;
    }
}
