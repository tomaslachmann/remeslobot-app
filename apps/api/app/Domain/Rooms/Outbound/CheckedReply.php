<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use Carbon\CarbonImmutable;

/**
 * Odpověď parťáka zákazníkovi po kontrole (`reply_customer`, invariant §1.3): text napsal model,
 * fráze tvrzení doplnil kód a kontrolní volání v něm nenašlo nic bez opory. Skládá ji jen nástroj
 * `reply_customer` (hlídá architektonický test), jiný volný text parťáka ven nejde.
 */
final readonly class CheckedReply implements OutboundContent
{
    /**
     * @param  list<array<string, mixed>>  $claims  tvrzení odpovědi, jak je poslal model; zůstanou u ní, ať je kdo odešle zná
     */
    public function __construct(private string $text, public array $claims = []) {}

    public function text(AssistantPersona $persona): string
    {
        return $this->text;
    }

    /** V režimu „mluvím jen já“ smí jen šablona předání a to, co řemeslník sám schválil (návrh §1.3). */
    public function allowedWhenSilent(): bool
    {
        return false;
    }

    /** Odpověď tahu v rozhovoru, stejně jako šablona předání. */
    public function partOfConversation(): bool
    {
        return true;
    }

    public function author(): AuthorKind
    {
        return AuthorKind::Assistant;
    }

    public function sendWindow(): string
    {
        return CompanyWindow::NAME;
    }

    public function validUntil(): ?CarbonImmutable
    {
        return null;
    }

    /** Text není ze šablony ani z návrhu: odkud je, říká krok tahu pod klíčem zprávy. Tvrzení zůstanou u zprávy (#793). */
    public function references(): array
    {
        return $this->claims === [] ? [] : ['claims' => $this->claims];
    }
}
