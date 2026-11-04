<?php

namespace App\Domain\Assistant\Internal;

/**
 * Druh kroku tahu (`assistant_turn_steps.kind`, CHECK; CONTEXT: Krok tahu). Je to jen štítek
 * řádku: každý druh zapisuje jedno místo jádra a jádro se podle něj nevětví. `tool_call`
 * a `event` zatím nikdo nezapisuje.
 */
enum TurnStepKind: string
{
    /** Odpověď modelu s id záznamu volání, uložená dřív, než se provede první nástroj. */
    case ModelReply = 'model_reply';

    /** Selhané volání nese záznam známé části útraty, nikoli odpověď k obnovení. */
    case ModelFailure = 'model_failure';

    /** Rozhodnutí brány o jednom volání nástroje. */
    case GateDecision = 'gate_decision';

    case ToolCall = 'tool_call';

    /** Volání nástroje dostalo výsledek (odkazy, ne text). */
    case ToolResult = 'tool_result';

    /** Tah položil řemeslníkovi otázku (návrh). */
    case Proposal = 'proposal';

    case Event = 'event';

    /** Položka okna diktátu, kterou zahodil převod výstupu nebo stabilizátor: slot a důvod. */
    case Discard = 'discard';
}
