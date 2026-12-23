<?php

namespace App\Domain\Rooms\Outbound\Tradesman;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Outbound\OutboundContent;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use Carbon\CarbonImmutable;

/**
 * Text, který řemeslník zákazníkovi napsal sám („Píšu sám“, #180): agenta obchází a odejde
 * přesně tak, jak ho napsal, ani o znak jinak (bez ořezu, normalizace a oznámení AI). Mluví za
 * řemeslníka osobně. Skládá ho jen {@see TradesmanMessages} za řemeslníka (hlídá architektonický
 * test), parťák ho nikdy nedostane.
 */
final readonly class TradesmanText implements OutboundContent
{
    /** Okno zpráv textu řemeslníka: okno firmy; podle něj čeká i volba „Ráno v …“ ({@see TradesmanMessages::morning()}). */
    public const string WINDOW = CompanyWindow::NAME;

    public function __construct(public string $text, private ?string $authorUserId = null) {}

    /** Text beze změny; persona parťáka se ho netýká. */
    public function text(AssistantPersona $persona, ?string $recipientId = null): string
    {
        return $this->text;
    }

    /** Řemeslník mluví sám za sebe, i v režimu „mluvím jen já“. */
    public function allowedWhenSilent(): bool
    {
        return true;
    }

    /** Text řemeslníka: zákaz kontaktu ani dohoda ho nedrží (#1038). */
    public function heldAsAssistant(): bool
    {
        return false;
    }

    /** Psaná zpráva, ne odpověď tahu v hovoru. */
    public function partOfConversation(): bool
    {
        return false;
    }

    public function author(): AuthorKind
    {
        return AuthorKind::Tradesman;
    }

    /** Okno firmy; zprávu řemeslníka tiché hodiny nedrží (původ `tradesman`). */
    public function sendWindow(): string
    {
        return self::WINDOW;
    }

    public function validUntil(): ?CarbonImmutable
    {
        return null;
    }

    /** Člen firmy, který text napsal: výloha ho podepíše jeho jménem (#1211). */
    public function references(): array
    {
        return $this->authorUserId === null ? [] : ['author_user_id' => $this->authorUserId];
    }
}
