<?php

namespace App\Domain\Rooms\Outbound\Templates;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundContent;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Šablona zprávy vykreslená s tvrzeními: obsah odchozí zprávy, ve kterém model nic nenapsal,
 * a proto neprochází kontrolou tvrzení (návrh §2.2). Vzniká jen v {@see MessageTemplates::render()}
 * (hlídá `OutboundBoundaryTest`), takže tvrzení vždy odpovídají tomu, co šablona vyžaduje.
 */
final readonly class RenderedTemplate implements OutboundContent
{
    public function __construct(private MessageTemplate $template, private TemplateClaims $claims) {}

    /**
     * Odmítnutí tu nevzniká: tvrzení ověřil registr při vykreslení.
     *
     * @throws LogicException modul šablony čte tvrzení, které nevyžaduje (chyba modulu, ne odmítnutí)
     */
    public function text(AssistantPersona $persona): string
    {
        return $this->template->text($this->claims, $persona);
    }

    public function allowedWhenSilent(): bool
    {
        return $this->template->allowedWhenSilent();
    }

    public function partOfConversation(): bool
    {
        return $this->template->partOfConversation();
    }

    /** Šablonu posílá parťák. */
    public function author(): AuthorKind
    {
        return AuthorKind::Assistant;
    }

    /** Původ, se kterým šablonu posílá tah ({@see MessageTemplate::turnOrigin()}). */
    public function turnOrigin(): ?InitiatedBy
    {
        return $this->template->turnOrigin();
    }

    public function sendWindow(): string
    {
        return $this->template->sendWindow();
    }

    public function validUntil(): ?CarbonImmutable
    {
        return $this->template->validUntil($this->claims);
    }

    public function references(): array
    {
        return ['template' => $this->template->name()];
    }
}
