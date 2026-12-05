<?php

namespace App\Domain\Documents\Messages\Issued;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\CustomerPortal\Messages\PortalLinkClaim;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Documents\Messages\InvoiceClaim;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;

/**
 * Faktura zákazníkovi po vystavení (#277, UC-6 story #51; návrh 18d: krátká, vlídná, s odkazem): částka, splatnost
 * a VS z tvrzení {@see InvoiceClaim}, odkaz do portálu z {@see PortalLinkClaim}, kde je faktura, PDF a QR platba
 * (#278). Posílá ji jen souhlas řemeslníka na kartě „Vystavit a poslat“ ({@see PortalMessages}); PDF jde odkazem,
 * ne přílohou. QR v textu zprávy není (jen e-mail, #244). Text schvaluje zakladatel před sloučením.
 */
final readonly class InvoiceIssuedTemplate extends MessageTemplate
{
    public const string NAME = 'invoice_issued';

    public function name(): string
    {
        return self::NAME;
    }

    public function requires(): array
    {
        return [InvoiceClaim::class, PortalLinkClaim::class];
    }

    /** Nic nového neslibuje a myšlení ji neposílá: odejde jen na souhlas řemeslníka s kartou. */
    public function area(): ?string
    {
        return null;
    }

    /**
     * Je o penězích: téma pro dohodu „nikdy nezahajuj“ (#260). Zprávu na souhlas řemeslníka dohoda nedrží (původ
     * `tradesman`), téma ale má každá šablona.
     *
     * @return class-string<TemplateArea>
     */
    public function topic(): string
    {
        return MoneyArea::class;
    }

    /** Řemeslník ji podepsal sám, takže smí i do „mluvím jen já“. */
    public function allowedWhenSilent(): bool
    {
        return true;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        $invoice = $claims->get(InvoiceClaim::class);
        $url = $claims->get(PortalLinkClaim::class)->url;
        $sent = sprintf('Posílám vám fakturu na %s se splatností %s', SpokenAmount::of($invoice->payable), SpokenTime::date(LocalDate::fromString($invoice->dueDate->format('Y-m-d'))));

        return $invoice->paysToAccount
            ? "{$sent}, variabilní symbol {$invoice->variableSymbol}. Fakturu, PDF i QR platbu najdete tady: {$url}"
            : "{$sent}. Fakturu i PDF najdete tady: {$url}";
    }
}
