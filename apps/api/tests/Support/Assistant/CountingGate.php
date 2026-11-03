<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Gate\RiskClass\RiskClassGate;
use App\Domain\Assistant\Gate\ToolGate;

/**
 * Brána v testu: rozhoduje jako vázaná brána (režim, třída rizika) a počítá, o kterých voláních rozhodovala.
 */
final class CountingGate implements ToolGate
{
    /** @var list<string> id volání, o kterých brána rozhodla */
    public static array $decided = [];

    public function __construct(private readonly RiskClassGate $gate) {}

    public function decide(ToolCall $call, AssistantTurn $turn): GateVerdict
    {
        self::$decided[] = $call->id;

        return $this->gate->decide($call, $turn);
    }

    public function refuse(ToolCall $call, string $reason): GateVerdict
    {
        return $this->gate->refuse($call, $reason);
    }
}
