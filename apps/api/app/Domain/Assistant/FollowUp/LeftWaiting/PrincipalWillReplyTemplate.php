<?php

namespace App\Domain\Assistant\FollowUp\LeftWaiting;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use Illuminate\Support\Str;

/**
 * Šablona „ozve se vám sám“ (CONTEXT: Šablona zprávy, #1072): Bára zákazníkovi slíbila odpověď nebo termín,
 * řemeslník kartu zamítl, stáhl, neprošla, nebo podržený termín odmítl, a zákazník se dozví, že se mu
 * zastupovaný člen ozve sám. Zakladatel 8. 11. 2026 (O-07 v #746): „Šablona (Recommended)“, „Pan Hájek se
 * vám ozve sám.“, bez modelu. Jméno a rod zastupovaného nese persona ({@see AssistantPersona::principal()},
 * #1061); dokud ho nezná, je to „řemeslník“ jako v šabloně předání. Žádné tvrzení nevyžaduje.
 *
 * Zákazník teď nepsal, takže zprávu zahajuje parťák a v noci počká na ráno (zakladatel 14. 11. 2026: „Počkat
 * na ráno (Recommended)“) v okně firmy jako ostatní šablony. Mluví za řemeslníka, v režimu „mluvím jen já“
 * neodejde (výchozí {@see MessageTemplate::allowedWhenSilent()}); zákazník, který ke kartě dostal šablonu
 * předání, ji nedostane vůbec ({@see CustomerLeftWaiting}).
 */
final readonly class PrincipalWillReplyTemplate extends MessageTemplate
{
    public const string NAME = 'principal_will_reply';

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

        return Str::ucfirst($principal->nominative).' se vám ozve '.$principal->pick('sama', 'sám').'.';
    }
}
