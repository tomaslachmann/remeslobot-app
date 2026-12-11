<?php

namespace App\Domain\Assistant\Tools\Remember\Subjects\Tradesman;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Modes\Tradesman\TradesmanMode;
use App\Domain\Assistant\Tools\Remember\Subjects\RememberSubject;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemorySubject;

/**
 * Paměť o řemeslníkovi („mezi 12 a 13 má klid“, „kolínko = přechodová lišta“): o tom členovi firmy,
 * se kterým Bára právě mluví. Kdo to je, dává rozhovor tahu, nikdy argument modelu: co Bára ví
 * o jednom členovi, nepatří k druhému (recenze #876). Tah řemeslníka běží jen nad rozhovorem
 * aktivního člena ({@see TradesmanMode::actor()}) a členství ověří i zápis paměti. V myšlení (Hlídač, #1221) Bára
 * s nikým nemluví a subjekt tahu není člen: paměť o řemeslníkovi tam nevznikne.
 */
final readonly class TradesmanSubject implements RememberSubject
{
    /** TODO(#746): text pro model bez evalu. */
    public const string NO_CONVERSATION = 'Nic se neuložilo: teď s žádným řemeslníkem nemluvíš. Pamatovat si o řemeslníkovi jde jen v rozhovoru s ním.';

    public function name(): string
    {
        return MemorySubject::Tradesman->value;
    }

    public function resolve(ToolCall $call, ToolRun $run): string|ToolOutcome
    {
        // ID subjektu rozhovoru je uživatel, jemuž rozhovor patří; za uživatele jedná jen tah v rozhovoru s ním.
        // Hlídač jedná za člena jen u volání nástroje se značkou `FollowsTradesmanAnswer` (#1927); `remember` ji nemá, takže
        // v myšlení tu aktér dál znamená „s nikým nemluví“ a hranice #1221 drží.
        return $run->actor()->actsForUser() ? $run->turn->subjectId : ToolOutcome::error(self::NO_CONVERSATION);
    }

    public function savedTo(Memory $memory): array
    {
        return ['about' => 'řemeslník, se kterým mluvíš'];
    }
}
