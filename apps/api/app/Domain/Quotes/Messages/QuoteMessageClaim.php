<?php

namespace App\Domain\Quotes\Messages;

use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Time\LocalDate;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Tvrzení šablony zprávy s odkazem na nabídku (#1530, CONTEXT: Tvrzení): poslední den platnosti odeslané verze, kterou
 * zákazník v portálu uvidí, a okamžik, kdy platnost skončí (půlnoc po posledním dni v pásmu firmy). Skládá ho kód
 * z verze (`QuoteRevision::validUntil()`), nikdy z textu modelu. Částku nenese: větu o dani k ní by tvrzení jako
 * text neuneslo a portál ji ukáže u nabídky (ticket: částka jen tvrzením `quote`).
 */
final readonly class QuoteMessageClaim implements TemplateClaim
{
    /**
     * @param  CarbonImmutable|null  $validUntil  poslední den platnosti (půlnoc UTC); `null` = verze platnost nemá
     * @param  CarbonImmutable|null  $expiresAt  konec posledního dne platnosti v pásmu firmy; `null` = platí stále
     */
    private function __construct(public ?CarbonImmutable $validUntil, public ?CarbonImmutable $expiresAt) {}

    /** Poslední den platnosti `$until` verze nabídky v pásmu firmy `$timezone`. */
    public static function of(?LocalDate $until, Timezone $timezone): self
    {
        return $until === null ? new self(null, null) : new self(CarbonImmutable::parse((string) $until, 'UTC'), $timezone->days($until, $until)->end);
    }
}
