<?php

namespace App\Domain\Assistant\Gate;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Tools\TurnTool;
use LogicException;

/**
 * Volání nástroje, o kterém brána rozhoduje, jak ho vidí kroky tabulky ({@see GateStep}): volání,
 * tah, modul režimu a nástroj (`null` = model volá nástroj, který katalog nemá). Rozsah režimu
 * a zákazníka, o kterém mluví nástroj, načte nejvýš jednou.
 */
final class GateCall
{
    private ?TurnScope $scope = null;

    private bool $claimedRead = false;

    private ?string $claimed = null;

    public function __construct(
        public readonly ToolCall $call,
        public readonly AssistantTurn $turn,
        public readonly TurnMode $mode,
        public readonly ?TurnTool $tool,
    ) {}

    /**
     * Nástroj volání. Kroky po allowlistu režimu ho mají vždy.
     *
     * @throws LogicException když katalog nástroj nemá (krok se ptá před allowlistem)
     */
    public function tool(): TurnTool
    {
        return $this->tool ?? throw new LogicException("Nástroj {$this->call->name} v katalogu není, krok brány se ho nemá ptát.");
    }

    /** Rozsah zákazníka, který dává režim tahu (#344, review #348 S2). */
    public function scope(): TurnScope
    {
        return $this->scope ??= $this->mode->scope($this->turn);
    }

    /** Zákazník, o kterém mluví nástroj z cílového agregátu ({@see TurnTool::person()}). */
    public function claimed(): ?string
    {
        if (! $this->claimedRead) {
            $this->claimed = $this->tool()->person($this->call, $this->turn);
            $this->claimedRead = true;
        }

        return $this->claimed;
    }

    /** Zákazník, v jehož rozsahu brána rozhoduje: zákazník režimu, jinak ten z nástroje. */
    public function person(): ?string
    {
        return $this->scope()->person($this->claimed());
    }
}
