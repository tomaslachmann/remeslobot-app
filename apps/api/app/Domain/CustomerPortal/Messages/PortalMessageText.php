<?php

namespace App\Domain\CustomerPortal\Messages;

use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Tenancy\CompanyContext;

/**
 * Znění zprávy s odkazem do portálu, jak ho uloží odeslání ({@see PortalMessages}), pro kartu schválení (#2011):
 * tatáž šablona z registru a tatáž tvrzení jako při odeslání, vykreslená bez vydání odkazu. Text nese jen zástupné místo
 * odkazu ({@see PortalMessageLink::PLACEHOLDER}), takže se z odkazu nic nevyzradí; pozdrav a oznámení AI doplňuje
 * až doručení první zprávy v místnosti ({@see AiDisclosure}) a na kartě nejsou. Karta znění jen zobrazí, nikde se
 * neskládá podruhé.
 */
final readonly class PortalMessageText
{
    /** Zástupné ID odkazu: odkaz se pro náhled nevydává, text ho nečte. */
    private const string PREVIEW_REF = 'preview';

    public function __construct(private MessageTemplates $templates, private CustomerPersonas $personas) {}

    /** Znění šablony `$templateId` s tvrzeními `$claims` pro firmu `$companyId`. */
    public function of(string $companyId, string $templateId, TemplateClaim ...$claims): string
    {
        $rendered = $this->templates->renderLinked($templateId, new MessageLinkRef(PortalMessageLink::NAME, self::PREVIEW_REF), ...$claims);

        return CompanyContext::run($companyId, fn (): string => $rendered->text($this->personas->of($companyId)));
    }
}
