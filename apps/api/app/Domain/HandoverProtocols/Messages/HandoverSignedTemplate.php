<?php

namespace App\Domain\HandoverProtocols\Messages;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;

/**
 * Podepsaný předávací protokol zákazníkovi (#1579, story #55 UC-8): krátká zpráva s odkazem do portálu
 * ({@see PortalMessageLink}), kde je protokol a jeho PDF. Text nese jen zástupné místo odkazu; adresu s tokenem
 * dosadí až odeslání (dodatek ADR 0047). Posílá ji jen {@see SendSignedHandoverProtocols}, až je PDF hotové; souhlas
 * je podpis zákazníka na telefonu řemeslníka. PDF jde odkazem, ne přílohou. Text schvaluje zakladatel před sloučením.
 */
final readonly class HandoverSignedTemplate extends MessageTemplate
{
    public const string NAME = 'handover_protocol_signed';

    public function name(): string
    {
        return self::NAME;
    }

    public function link(): string
    {
        return PortalMessageLink::NAME;
    }

    /** Nic nového neslibuje a myšlení ji neposílá: odejde jen po podpisu protokolu. */
    public function area(): ?string
    {
        return null;
    }

    /**
     * Ostatní zprávy: téma pro dohodu „nikdy nezahajuj“ (#260). Zprávu po úkonu řemeslníka dohoda nedrží (původ
     * `tradesman`), téma ale má každá šablona.
     *
     * @return class-string<TemplateArea>
     */
    public function topic(): string
    {
        return MessagesArea::class;
    }

    /** Protokol podepsal zákazník na telefonu řemeslníka, takže smí i do „mluvím jen já“ (jako faktura po souhlasu). */
    public function allowedWhenSilent(): bool
    {
        return true;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        return 'Posílám vám podepsaný předávací protokol. Protokol i PDF najdete tady: '.PortalMessageLink::PLACEHOLDER;
    }
}
