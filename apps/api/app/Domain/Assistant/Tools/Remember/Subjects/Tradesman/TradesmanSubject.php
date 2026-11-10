<?php

namespace App\Domain\Assistant\Tools\Remember\Subjects\Tradesman;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\Remember\Subjects\RememberSubject;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemorySubject;

/**
 * Paměť o řemeslníkovi („mezi 12 a 13 má klid“, „kolínko = přechodová lišta“): o tom členovi firmy,
 * se kterým Bára právě mluví. Kdo to je, dává rozhovor tahu, nikdy argument modelu: co Bára ví
 * o jednom členovi, nepatří k druhému (recenze #876).
 */
final readonly class TradesmanSubject implements RememberSubject
{
    private const string NO_CONVERSATION = 'O řemeslníkovi si něco zapamatuješ jen v rozhovoru s ním. Nic se neuložilo.';

    public function name(): string
    {
        return MemorySubject::Tradesman->value;
    }

    public function resolve(ToolCall $call, ToolRun $run): string|ToolOutcome
    {
        // ID subjektu rozhovoru je uživatel, jemuž rozhovor patří.
        return $run->turn->subjectType === ConversationTurnSubject::NAME ? $run->turn->subjectId : ToolOutcome::error(self::NO_CONVERSATION);
    }

    public function savedTo(Memory $memory): array
    {
        return ['about' => 'řemeslník, se kterým mluvíš'];
    }
}
