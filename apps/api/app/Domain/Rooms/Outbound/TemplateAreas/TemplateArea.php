<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Actions\Risk\ActionArea;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Rooms\Outbound\TemplateAreas\QuoteFollowUps\QuoteFollowUpsArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;

/**
 * Oblast samostatnosti, do které patří slibující šablona zprávy ({@see MessageTemplate::area()}; #227, ticket:
 * `work_kind` `appointments`, `money`, `messages`). Oblast je typ se značkou třídy rizika: brána o šabloně, kterou
 * parťák zákazníkovi zahajuje, rozhodne třídou rizika oblasti a samostatností pro ni ({@see AreaPermissions}, #58).
 * Každá oblast je modul v podsložce; jádro se podle oblasti nevětví. Oblast `money` zatím žádná šablona nemá, jmenuje ji
 * jen dohoda „nikdy nezahajuj“ (#260).
 *
 * Oblast šablony je zároveň oblastí akcí ({@see ActionArea}): jeden seznam oblastí, typ akce ji deklaruje značkou
 * z {@see ActionArea::markers()} (#1613).
 */
interface TemplateArea extends ActionArea
{
    /**
     * Jméno oblasti v nastavení samostatnosti (`work_kind`) a v registru oblastí akcí. Modul oblasti sám značku oblasti
     * nenese: šablona, o které brána rozhoduje třídou oblasti (`MessageTemplate::area()`), oblast akce nemá a povolení
     * oblasti nedostane, šablona z myšlení jde dál na kartu. Výjimkou je připomenutí nabídky ({@see QuoteFollowUpsArea},
     * #56), které dohoda pouští.
     */
    public function name(): string;

    /** O čem zprávy oblasti jsou, jako doplnění „zprávy …“ v kanonické větě dohody „nikdy nezahajuj“ (#260 b3): „o penězích“. */
    public function about(): string;
}
