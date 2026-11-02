<?php

namespace App\Domain\Assistant\Replies;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;

/**
 * Port na modul odchozích zpráv (#36): zprávu, kterou tah předává zákazníkovi, zařadí jako
 * odchozí zprávu místnosti přes `Actions::run` se zadaným klíčem. Odeslání, tiché hodiny, strop
 * zahajovaných zpráv a okno na vrácení řeší #36. Implementaci váže #36; dokud není, tah
 * zákazníkovi nic nepředá (otázka řemeslníkovi vznikne i tak).
 */
interface CustomerOutbox
{
    public function send(Actor $actor, OutgoingMessage $message, string $idempotencyKey): Result;
}
