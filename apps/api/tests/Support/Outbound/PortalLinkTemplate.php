<?php

namespace Tests\Support\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;

/** Šablona s odkazem do portálu jen pro testy (#277): text nese zástupné místo, adresu dosadí odeslání. */
final readonly class PortalLinkTemplate extends MessageTemplate
{
    public const string NAME = 'test_portal_link';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Oblast zpráv: testovací šablona s odkazem.
     *
     * @return class-string<TemplateArea>
     */
    public function area(): string
    {
        return MessagesArea::class;
    }

    public function link(): string
    {
        return PortalMessageLink::NAME;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        return 'Fakturu najdete tady: '.PortalMessageLink::PLACEHOLDER;
    }
}
