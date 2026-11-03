<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;

/**
 * Port na modul odchozích zpráv (#36), jediný pro všechny zprávy parťáka zákazníkovi: šablony
 * z tahu i odpovědi schválené návrhem. Zprávu zařadí do místnosti přes `Actions::run` se
 * zadaným klíčem; odeslání, tiché hodiny, strop zahajovaných zpráv a okno na vrácení řeší #36.
 *
 * Kontrakt pro #36:
 * - obsah je jen {@see MessageTemplate} (vykreslí ji s personou zprávy), nebo
 *   {@see ApprovedReply} (tvrzení rozloží při odeslání); jiný obsah port nedostane;
 * - nese-li zpráva oznámení AI ({@see OutboundMessage::$disclosure}), odejde jím začínající,
 *   jinak vůbec (tvrdá hranice ADR 0033 na straně odchozích zpráv);
 * - odmítnutí (strop, pevná hranice) je výsledek `Result`, ne výjimka;
 * - platí kontrakt `DeferredCommand::execute()`: jen zápis v transakci, odeslání až po commitu.
 *
 * Volá ho jen {@see CustomerOutbox}. Implementaci váže #36; dokud není, zákazník nic nedostane.
 */
interface OutboundMessages
{
    public function send(Actor $actor, OutboundMessage $message, string $idempotencyKey): Result;
}
