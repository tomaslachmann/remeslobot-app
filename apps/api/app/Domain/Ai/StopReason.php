<?php

namespace App\Domain\Ai;

/**
 * Proč model přestal psát. Doménový: překladač převede důvod poskytovatele, neznámý na `Unknown`.
 */
enum StopReason: string
{
    /** Odpověď je hotová (i po zastavovací sekvenci). */
    case EndTurn = 'end_turn';

    /** Model čeká na výsledky nástrojů. */
    case ToolCall = 'tool_call';

    /** Došel limit tokenů, odpověď je useknutá. */
    case MaxTokens = 'max_tokens';

    /** Model odmítl odpovědět (bezpečnostní klasifikátor, filtr obsahu). */
    case Refused = 'refused';

    /** Došlo kontextové okno: historii je potřeba zkrátit. */
    case ContextExceeded = 'context_exceeded';

    /** Důvod, který doména nezná (i přerušení dlouhého tahu poskytovatelem); odpověď může být neúplná. */
    case Unknown = 'unknown';
}
