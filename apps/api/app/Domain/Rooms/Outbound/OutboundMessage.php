<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Templates\RenderedTemplate;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanText;
use App\Domain\Rules\Authorization\Consent;

/**
 * Odchozí zpráva zákazníkovi, jak ji dostane port {@see OutboundMessages} (#36). Skládá ji jen
 * {@see CustomerOutbox} (hlídá architektonický test): obsah je šablona z kódu, schválená
 * odpověď, odpověď po kontrole, nebo text, který řemeslník napsal sám; nikdy volný text parťáka
 * bez kontroly. Oznámení AI v ní není: přidá ho odchozí zpráva parťáka až při převzetí k odeslání (ADR 0033).
 */
final readonly class OutboundMessage
{
    public function __construct(
        public string $companyId,
        public string $roomId,
        public string $channel,
        /** Příchozí zpráva, na kterou zpráva odpovídá (komu a na jaký kontakt ji poslat); `null` u první zprávy člověku, který ještě nenapsal (#1921). */
        public ?string $replyToId,
        public RenderedTemplate|ApprovedReply|CheckedReply|TradesmanText $content,
        public InitiatedBy $initiatedBy,
        /** Kdo zprávu pustil ({@see Consent}); úkon zprávy ho nese až do odeslání. `null`, když to neví nikdo. */
        public ?Consent $consent,
        public AssistantPersona $persona,
        /** Počká na okno zpráv firmy, i když ji původ tichými hodinami nedrží („Ráno v …“, #465). */
        public bool $waitsForWindow = false,
        /** Zakázka, o které zpráva mluví (`room_messages.job_id`, #137); `null`, když ji odesílatel nezná. */
        public ?string $jobId = null,
        /** Řekl zakázku záznam nebo řemeslník, ne jen Bára? */
        public bool $jobConfirmed = false,
        /** Řekl člen na kartě „hned“? Pak na dobu zpráv nečeká ani zpráva, kterou Bára zahájila sama (#2550). */
        public bool $sentNow = false,
    ) {}
}
