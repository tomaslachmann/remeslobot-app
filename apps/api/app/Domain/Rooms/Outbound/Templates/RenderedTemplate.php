<?php

namespace App\Domain\Rooms\Outbound\Templates;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\OutboundContent;
use App\Domain\Rooms\Outbound\TemplateWordings\TemplateWordings;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Šablona zprávy vykreslená s tvrzeními: obsah odchozí zprávy, ve kterém model nic nenapsal,
 * a proto neprochází kontrolou tvrzení (návrh §2.2). Vzniká jen v {@see MessageTemplates::render()}
 * (hlídá `OutboundBoundaryTest`), takže tvrzení vždy odpovídají tomu, co šablona vyžaduje.
 */
final readonly class RenderedTemplate implements OutboundContent
{
    /**
     * @param  bool  $answering  šablona jde jako reakce tahu; `false` = zprávu zahajuje parťák sám ({@see initiated()})
     * @param  MessageLinkRef|null  $link  odkaz šablony ({@see MessageTemplate::link()}); text nese jen jeho zástupné místo
     */
    public function __construct(private MessageTemplate $template, private TemplateClaims $claims, private bool $answering = true, private ?MessageLinkRef $link = null) {}

    /**
     * Totéž jako zpráva, kterou parťák zahajuje sám (myšlení, #227): do místnosti, kde mluví jen řemeslník, neodejde
     * ani šablona, která tam smí jako reakce na zákazníka ({@see MessageTemplate::allowedWhenSilent()}). Platí i po
     * zařazení: řádek zprávy nese `allowed_when_silent = false`, takže ji režim zapnutý do převzetí zastaví (review #1261 S1).
     * Pravidlo je u volajícího, ne u původu zprávy (review #1261 L1): do „mluvím jen já“ smí jen šablona předání a potvrzení
     * přijetí a jako zahajovanou je posílá jen myšlení; potvrzení termínu od kódu (`CustomerConfirmations`) do „mluvím
     * jen já“ samo nesmí. Odvození z původu v `QueueMessage` by přidalo soubor nad
     * strop PR (rozhodnutí orchestrátora 21. 11. 2026); nový zahajující odesílatel šablony, která do „mluvím jen já“ smí,
     * musí volat tohle.
     */
    public function initiated(): self
    {
        return new self($this->template, $this->claims, false, $this->link);
    }

    /**
     * Odmítnutí tu nevzniká: tvrzení ověřil registr při vykreslení.
     *
     * @throws LogicException modul šablony čte tvrzení, které nevyžaduje (chyba modulu, ne odmítnutí)
     */
    public function text(AssistantPersona $persona, ?string $recipientId = null): string
    {
        // Znění schválené firmou, nebo výchozí (#56); hodnoty jsou v obou z tvrzení.
        return app(TemplateWordings::class)->text($this->template, $this->claims, $persona, $recipientId);
    }

    public function allowedWhenSilent(): bool
    {
        return $this->answering && $this->template->allowedWhenSilent();
    }

    /** Šablona, kterou zahajuje Bára sama ({@see initiated()}), i na pokyn řemeslníka; šablona jako reakce tahu ne. */
    public function heldAsAssistant(): bool
    {
        return ! $this->answering;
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

    /** Šablona, tvrzení, která chce mít v řádku zprávy ({@see MessageTemplate::recorded()}), a odkaz šablony. */
    public function references(): array
    {
        $recorded = $this->template->recorded($this->claims);

        return ['template' => $this->template->name()] + ($recorded === [] ? [] : ['claims' => $recorded]) + ($this->link === null ? [] : ['link' => $this->link]);
    }
}
