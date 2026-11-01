<?php

namespace App\Domain\Ai;

/**
 * Proč model přestal psát.
 */
enum StopReason: string
{
    /** Odpověď je hotová. */
    case EndTurn = 'end_turn';

    /** Model čeká na výsledky nástrojů. */
    case ToolUse = 'tool_use';

    /** Došel limit tokenů, odpověď je useknutá. */
    case MaxTokens = 'max_tokens';

    case StopSequence = 'stop_sequence';

    /** Poskytovatel přerušil dlouhý tah; pokračuje se dalším voláním. */
    case PauseTurn = 'pause_turn';

    /** Model odmítl odpovědět (bezpečnostní klasifikátor). */
    case Refusal = 'refusal';

    /** Došlo kontextové okno: historii je potřeba zkrátit. */
    case ModelContextWindowExceeded = 'model_context_window_exceeded';

    /** Poskytovatel vrátil důvod, který neznáme; odpověď přišla celá. */
    case Unknown = 'unknown';
}
