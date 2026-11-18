<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Result;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanText;

/**
 * Port na modul odchozích zpráv (#36), jediný pro všechny zprávy zákazníkovi: šablony z tahu,
 * odpovědi po kontrole, odpovědi schválené návrhem i text, který řemeslník napsal sám (#180). Zprávu zařadí do
 * místnosti přes `Actions::run` se zadaným klíčem; odeslání, tiché hodiny, strop zahajovaných
 * zpráv a okno na vrácení řeší #36.
 *
 * Kontrakt pro #36:
 * - obsah je jen {@see Templates\RenderedTemplate} (šablona vykreslená registrem; text složí s personou zprávy),
 *   {@see ApprovedReply} (text složí při zařazení), {@see CheckedReply} (beze změny), nebo
 *   {@see TradesmanText} (beze změny);
 *   jiný obsah port nedostane;
 * - první zpráva parťáka, která zákazníkovi v kanálu odejde, začíná oznámením AI (pevná
 *   hranice ADR 0033); rozhoduje se při převzetí k odeslání, ne při zařazení. Zpráva, kterou
 *   řemeslník napsal sám, oznámení nedostane a za parťáka ho neřekne;
 * - odmítnutí (strop, pevná hranice) je výsledek `Result`, ne výjimka;
 * - platí kontrakt `DeferredCommand::execute()`: jen zápis v transakci, odeslání až po commitu.
 *
 * Volá ho jen {@see CustomerOutbox}. Implementace je {@see OutboundQueue} (#36); testy ji smí
 * nahradit vlastní.
 */
interface OutboundMessages
{
    public function send(Actor $actor, OutboundMessage $message, string $idempotencyKey): Result;

    /**
     * Uložený výsledek zařazení (zpráva, nebo odmítnutí) pod klíčem `$idempotencyKey` s textem
     * `$body` v jedné z místností `$roomIds`, kanálem `$channel` (`null` = neporovnává se)
     * a s volbou čekání na okno zpráv `$waitsForWindow` („Ráno v …“, #465), nebo `null`, když
     * žádné nebylo. Nic neprovede ani nezapíše.
     *
     * @param  list<string>  $roomIds
     *
     * @throws IdempotencyKeyConflict klíč patří jinému příkazu
     */
    public function stored(Actor $actor, array $roomIds, string $body, ?string $channel, string $idempotencyKey, bool $waitsForWindow): ?Result;
}
