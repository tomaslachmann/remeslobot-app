<?php

namespace App\Domain\Proposals\Commands\CustomerReply;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;

/**
 * Port na odchozí zprávy (#36): schválenou odpověď zařadí jako odchozí zprávu do místnosti
 * přes `Actions::run` se zadaným klíčem. Implementaci váže #36; dokud není, návrh odpovědi
 * zákazníkovi nevznikne (`command_unavailable`).
 */
interface CustomerReplies
{
    public function send(Actor $actor, CustomerReply $reply, string $idempotencyKey): Result;
}
