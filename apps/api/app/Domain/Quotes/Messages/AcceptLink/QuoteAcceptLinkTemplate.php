<?php

namespace App\Domain\Quotes\Messages\AcceptLink;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;

/**
 * Odpověď zákazníkovi, který zprávou napsal, že nabídku bere (#1962, story Nabídka #47; zakladatel 25. 11. 2026:
 * „Pošle odkaz na přijetí (Doporučeno)“): poděkuje, dá odkaz do portálu s tlačítkem „Přijímám“ a řekne, že přijetí se
 * potvrzuje tam. Zpráva sama nabídku nepřijme. Odkaz je tentýž, který zákazník dostal se zprávou o nabídce
 * ({@see QuoteSentTemplate}); text nese jen jeho zástupné místo, adresu dosadí až odeslání (dodatek ADR 0047).
 *
 * Posílá ji tah se zákazníkem místo odpovědi po kontrole (nástroj `send_quote_acceptance_link`), proto původ odpovědi
 * ({@see turnOrigin()}): odejde hned i v noci a zákaz kontaktu ani dohoda ji nedrží, jako každou odpověď na zprávu
 * zákazníka. V režimu „mluvím jen já“ neodejde: mluví za řemeslníka. Text schválil zakladatel 12. 12. 2026 („S odkazem
 * níže (Doporučeno)“).
 */
final readonly class QuoteAcceptLinkTemplate extends MessageTemplate
{
    public const string NAME = 'quote_accept_link';

    public function name(): string
    {
        return self::NAME;
    }

    public function link(): string
    {
        return PortalMessageLink::NAME;
    }

    /** Nic nového neslibuje a myšlení ji neposílá: odejde jen jako odpověď tahu se zákazníkem. */
    public function area(): ?string
    {
        return null;
    }

    /**
     * Je o nabídce, tedy o penězích, jako zpráva o odeslané nabídce. Odpověď na zprávu zákazníka dohoda „nikdy
     * nezahajuj“ nedrží, téma ale má každá šablona.
     *
     * @return class-string<TemplateArea>
     */
    public function topic(): string
    {
        return MoneyArea::class;
    }

    public function turnOrigin(): InitiatedBy
    {
        return InitiatedBy::Reply;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        $url = PortalMessageLink::PLACEHOLDER;

        return "Děkuji! Nabídku přijmete tlačítkem „Přijímám“ v odkazu níže, přijetí se potvrzuje tam, ne touhle zprávou: {$url}";
    }
}
