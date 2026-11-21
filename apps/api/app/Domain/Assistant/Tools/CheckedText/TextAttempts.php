<?php

namespace App\Domain\Assistant\Tools\CheckedText;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\ReplyCustomer\Draft\ReplyAttempts;
use App\Domain\Assistant\Tools\ToolOutcome;

/**
 * Pokusy nástroje, který píše zákazníkovi text po kontrole ({@see CheckedText}): kolik pokusů spotřebuje nález
 * a kolik chyba kontraktu, ví nástroj sám (`reply_customer`: {@see ReplyAttempts}).
 */
interface TextAttempts
{
    /**
     * Nález kontroly nebo brány: s dalším pokusem dostane model `$retry`. Bez něj tah končí a výsledek nese jen
     * `$reason`.
     */
    public function finding(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome;

    /** Chyba kontraktu: model dostane `$retry`, dokud má tah volání; pak tah končí a výsledek nese jen `$reason`. */
    public function malformed(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome;
}
