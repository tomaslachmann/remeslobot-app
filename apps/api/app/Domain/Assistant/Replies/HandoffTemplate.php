<?php

namespace App\Domain\Assistant\Replies;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;

/**
 * Šablona předání (CONTEXT: Šablona zprávy): zákazník se dozví, že odpověď dá zastupovaný člen
 * sám a parťák mu to napíše („Tohle vám řekne pan Hájek sám, napíšu mu to.“, #1061). Jméno a rod
 * zastupovaného nese persona ({@see AssistantPersona::principal()}); dokud ho nezná, je to
 * „řemeslník“ jako dosud. V rodě parťáka je věta neutrální. Žádné tvrzení nevyžaduje.
 */
final readonly class HandoffTemplate extends MessageTemplate
{
    public const string NAME = 'handoff';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Oblast zpráv výslovně (#1613): stejné zařazení jako dřív, kdy ho dávala výchozí hodnota `MessageTemplate::area()`.
     *
     * @return class-string<TemplateArea>
     */
    public function area(): string
    {
        return MessagesArea::class;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        $principal = $persona->principal();

        return "Tohle vám řekne {$principal->nominative} ".$principal->pick('sama', 'sám').', napíšu '.$principal->pick('jí', 'mu').' to.';
    }

    /** Předání smí ven i v režimu „mluvím jen já“: nic za řemeslníka neříká (návrh §1.3). */
    public function allowedWhenSilent(): bool
    {
        return true;
    }

    /** Druhé předání neodejde, dokud zákazníkovi nepřišla odpověď (#1182, zákazník by dostal tutéž větu znovu). */
    public function repeatsWhileAwaitingAnswer(): bool
    {
        return false;
    }

    /** Zákazník po předání pořád čeká, odpovědí to není (zakladatel 5. 11. 2026 k #529: „Nepočítá se“). */
    public function turnOrigin(): InitiatedBy
    {
        return InitiatedBy::Handoff;
    }
}
