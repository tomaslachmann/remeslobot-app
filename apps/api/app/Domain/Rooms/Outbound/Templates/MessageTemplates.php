<?php

namespace App\Domain\Rooms\Outbound\Templates;

use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Šablony zpráv zákazníkovi bez modelu (návrh §2.2, #215): registr modulů {@see MessageTemplate}
 * pod {@see RoomsServiceProvider::TEMPLATES} a jediná cesta, jak z šablony udělat obsah odchozí
 * zprávy. Text nese jen pevná slova šablony a hodnoty z tvrzení; oznámení AI a pozdrav přidá
 * převzetí k odeslání ({@see AiDisclosure}), stejně jako každé zprávě parťáka. Model se nevolá
 * a kontrola tvrzení neproběhne, protože v textu není nic, co by napsal model.
 *
 * Podle šablony se nevětví: nová šablona je nový modul a registrace.
 *
 * TODO(#56): oslovení zákazníka. Potvrzené oslovení (`persons.vocative`: navrhne agent, potvrdí
 * řemeslník) ani jednorázový převod tónu se schválením ještě nejsou; do té doby je pozdrav
 * neutrální ({@see AiDisclosure::GREETING}).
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
     * @throws LogicException neregistrovaná šablona, nebo jiná tvrzení, než šablona vyžaduje
     */
    public function render(string $templateId, TemplateClaim ...$claims): RenderedTemplate
    {
        $template = $this->get($templateId);
        $given = new TemplateClaims(...$claims);
        $required = $template->requires();
        sort($required);

        if ($given->types() !== $required) {
            throw new LogicException(sprintf('Šablona zprávy %s vyžaduje tvrzení [%s], dostala [%s].', $templateId, implode(', ', $required), implode(', ', $given->types())));
        }

        return new RenderedTemplate($template, $given);
    }
}
