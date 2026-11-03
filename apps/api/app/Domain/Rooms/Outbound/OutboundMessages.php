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
 *   {@see ApprovedReply} (text složí při zařazení); jiný obsah port nedostane;
 * - první zpráva parťáka, která zákazníkovi v kanálu odejde, začíná oznámením AI (pevná
 *   hranice ADR 0033); rozhoduje se při převzetí k odeslání, ne při zařazení;
 * - odmítnutí (strop, pevná hranice) je výsledek `Result`, ne výjimka;
 * - platí kontrakt `DeferredCommand::execute()`: jen zápis v transakci, odeslání až po commitu.
 *
 * Volá ho jen {@see CustomerOutbox}. Implementace je {@see OutboundQueue} (#36); testy ji smí
 * nahradit vlastní.
 */
interface OutboundMessages
{
    public function send(Actor $actor, OutboundMessage $message, string $idempotencyKey): Result;
}
