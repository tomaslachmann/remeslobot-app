<?php

namespace App\Domain\Quotes\Messages;

use App\Domain\Quotes\QuoteRevision;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Time\LocalDate;

/**
 * Tvrzení šablony zprávy s odkazem na nabídku (#1530, CONTEXT: Tvrzení): poslední den platnosti odeslané verze, kterou
 * zákazník v portálu uvidí. Skládá ho kód z verze ({@see QuoteRevision::validUntil()}), nikdy z textu modelu. Částku
 * nenese: větu o dani k ní by tvrzení jako text neuneslo a portál ji ukáže u nabídky (ticket: částka jen tvrzením `quote`).
 */
final readonly class QuoteMessageClaim implements TemplateClaim
{
    /** @param  LocalDate|null  $validUntil  poslední den platnosti; `null` = verze platnost nemá */
    private function __construct(public ?LocalDate $validUntil) {}

    public static function of(QuoteRevision $revision): self
    {
        return new self($revision->validUntil());
    }
}
