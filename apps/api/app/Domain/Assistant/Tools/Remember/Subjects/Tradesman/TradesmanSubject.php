<?php

namespace App\Domain\Assistant\Tools\Remember\Subjects\Tradesman;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Modes\Tradesman\TradesmanMode;
use App\Domain\Assistant\Tools\Remember\Subjects\RememberSubject;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemorySubject;

/**
 * Paměť o řemeslníkovi („mezi 12 a 13 má klid“, „kolínko = přechodová lišta“): o tom členovi firmy,
 * se kterým Bára právě mluví. Kdo to je, dává rozhovor tahu, nikdy argument modelu: co Bára ví
 * o jednom členovi, nepatří k druhému (recenze #876). Tah řemeslníka běží jen nad rozhovorem
 * aktivního člena ({@see TradesmanMode::actor()}) a členství ověří i zápis paměti.
 */
final readonly class TradesmanSubject implements RememberSubject
{
    public function name(): string
    {
        return MemorySubject::Tradesman->value;
    }

    public function resolve(ToolCall $call, ToolRun $run): string
    {
        // ID subjektu rozhovoru je uživatel, jemuž rozhovor patří.
        return $run->turn->subjectId;
    }

    public function savedTo(Memory $memory): array
    {
        return ['about' => 'řemeslník, se kterým mluvíš'];
    }
}
