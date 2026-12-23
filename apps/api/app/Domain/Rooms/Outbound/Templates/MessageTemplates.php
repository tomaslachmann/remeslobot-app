<?php

namespace App\Domain\Rooms\Outbound\Templates;

use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\TemplateWordings\TemplateWordings;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Šablony zpráv zákazníkovi bez modelu (návrh §2.2, #215): registr modulů {@see MessageTemplate}
 * pod {@see RoomsServiceProvider::TEMPLATES} a jediná cesta, jak z šablony udělat obsah odchozí
 * zprávy. Text nese jen pevná slova šablony a hodnoty z tvrzení; oznámení AI a pozdrav přidá
 * převzetí k odeslání ({@see AiDisclosure}), stejně jako každé zprávě parťáka. Pozdrav nese potvrzené
 * oslovení zákazníka (`persons.vocative`, #56: řekl nebo potvrdil ho řemeslník), bez něj je neutrální
 * ({@see AiDisclosure::greeting()}). Při odeslání se model nevolá a kontrola tvrzení neproběhne: text je z kódu,
 * nebo ze znění, které firma schválila jednou ({@see TemplateWordings}, #56: převedl ho model, řemeslník ho viděl
 * celé a potvrdil) a do kterého kód jen dosazuje hodnoty z tvrzení.
 *
 * Podle šablony se nevětví: nová šablona je nový modul a registrace.
 *
 * TODO(#56): znění firmy zatím připouští jen připomenutí nabídky; ostatní šablony mají text jen z kódu a vykají.
 * Další šablona k tomu potřebuje příjemce všude, kde se text skládá mimo odeslání: v přeověření faktury
 * (`InvoiceStillOpenRecheck`), v kartě šablony (`TemplateDraft::compose()`) a v náhledu zprávy s odkazem (`PortalMessageText::of()`).
 *
 * @extends NamedRegistry<MessageTemplate>
 */
final class MessageTemplates extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Šablona zprávy';
    }

    protected function type(): string
    {
        return MessageTemplate::class;
    }

    /**
     * Šablona `$templateId` s tvrzeními jako obsah pro {@see CustomerOutbox::send()}. Tvrzení musí
     * být přesně ta, která šablona vyžaduje: nic navíc a nic nechybí.
     *
     * @throws LogicException neregistrovaná šablona, šablona s odkazem ({@see renderLinked()}), nebo jiná tvrzení, než
     *                        šablona vyžaduje
     */
    public function render(string $templateId, TemplateClaim ...$claims): RenderedTemplate
    {
        return $this->rendered($templateId, null, array_values($claims));
    }

    /**
     * Totéž pro šablonu s odkazem ({@see MessageTemplate::link()}, #277): odkaz `$link` musí být druhu, který šablona
     * nese. Zpráva odkaz nese v řádku, uložený text jen zástupné místo.
     *
     * @throws LogicException šablona odkaz tohoto druhu nenese, nebo jiná tvrzení, než šablona vyžaduje
     */
    public function renderLinked(string $templateId, MessageLinkRef $link, TemplateClaim ...$claims): RenderedTemplate
    {
        return $this->rendered($templateId, $link, array_values($claims));
    }

    /**
     * Totéž s odkazem `$link`, když ho volající má ({@see renderLinked()}), jinak bez něj ({@see render()}): pro cesty,
     * které posílají šablony obojího druhu (zpráva ze šablony z myšlení a odpověď tahu zákazníkovi, #56).
     *
     * @throws LogicException šablona nese jiný odkaz, nebo jiná tvrzení, než šablona vyžaduje
     */
    public function renderWith(string $templateId, ?MessageLinkRef $link, TemplateClaim ...$claims): RenderedTemplate
    {
        return $this->rendered($templateId, $link, array_values($claims));
    }

    /**
     * @param  list<TemplateClaim>  $claims
     *
     * @throws LogicException
     */
    private function rendered(string $templateId, ?MessageLinkRef $link, array $claims): RenderedTemplate
    {
        $template = $this->get($templateId);
        if ($template->link() !== $link?->kind) {
            throw new LogicException(sprintf('Šablona zprávy %s nese odkaz [%s], dostala [%s].', $templateId, $template->link() ?? '', $link->kind ?? ''));
        }
        $given = new TemplateClaims(...$claims);
        $required = $template->requires();
        sort($required);

        if ($given->types() !== $required) {
            throw new LogicException(sprintf('Šablona zprávy %s vyžaduje tvrzení [%s], dostala [%s].', $templateId, implode(', ', $required), implode(', ', $given->types())));
        }

        return new RenderedTemplate($template, $given, link: $link);
    }
}
