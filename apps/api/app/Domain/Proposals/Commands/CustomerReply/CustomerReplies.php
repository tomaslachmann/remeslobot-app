<?php

namespace App\Domain\Proposals\Commands\CustomerReply;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\DeferredCommand;

/**
 * Port na odchozí zprávy (#36): schválenou odpověď zařadí jako odchozí zprávu do místnosti
 * přes `Actions::run` se zadaným klíčem, za parťáka (`Actor::assistant`), se schvalujícím
 * řemeslníkem v datech zprávy. Implementaci váže #36; dokud není, návrh odpovědi zákazníkovi
 * nevznikne (`command_unavailable`).
 *
 * Platí kontrakt {@see DeferredCommand::execute()}: jen zápis v transakci, odeslání až po
 * commitu mimo ni. #36 proto port nesmí napojit dřív než #128.
 */
interface CustomerReplies
{
    public function send(Actor $actor, CustomerReply $reply, string $idempotencyKey): Result;
}
