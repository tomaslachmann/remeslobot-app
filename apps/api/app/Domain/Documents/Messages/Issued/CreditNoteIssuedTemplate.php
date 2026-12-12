<?php

namespace App\Domain\Documents\Messages\Issued;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Documents\Messages\CreditNoteClaim;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;

/**
 * Dobropis zákazníkovi po vystavení (#1447, UC-9 story #51): stejná cesta jako faktura ({@see InvoiceIssuedTemplate}),
 * o kolik dobropis fakturu snižuje a kterou, z tvrzení {@see CreditNoteClaim}, a odkaz do portálu
 * ({@see PortalMessageLink}), kde je dobropis i jeho PDF. Text nese jen zástupné místo odkazu; adresu s tokenem
 * dosadí až odeslání (dodatek ADR 0047). Posílá ji jen souhlas řemeslníka s kartou dobropisu ({@see PortalMessages}).
 * Nic neslibuje (vrácení peněz ani zbytek k úhradě): zbytek ukáže portál živě. Text schvaluje zakladatel před sloučením.
 */
final readonly class CreditNoteIssuedTemplate extends MessageTemplate
{
    public const string NAME = 'credit_note_issued';

    public function name(): string
    {
        return self::NAME;
    }

    public function requires(): array
    {
        return [CreditNoteClaim::class];
    }

    public function link(): string
    {
        return PortalMessageLink::NAME;
    }

    /** Nic nového neslibuje a myšlení ji neposílá: odejde jen na souhlas řemeslníka s kartou. */
    public function area(): ?string
    {
        return null;
    }

    /**
     * Je o penězích jako faktura (téma pro dohodu „nikdy nezahajuj“, #260).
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
        $credit = $claims->get(CreditNoteClaim::class);

        return sprintf('Posílám vám dobropis na %s k faktuře %d. Dobropis i PDF najdete tady: %s', SpokenAmount::of($credit->amount), $credit->invoiceNumber, PortalMessageLink::PLACEHOLDER);
    }
}
