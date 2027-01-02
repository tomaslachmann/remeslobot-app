<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Actions\Risk\ActionArea;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rules\Kinds\AreaWords;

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
     * Jméno oblasti v nastavení samostatnosti (`work_kind`) a v registru oblastí akcí. O šabloně z myšlení brána rozhoduje
     * třídou oblasti (`MessageTemplate::area()`): dohoda ji pustí jen v oblasti, která sama sebe uvádí mezi značkami
     * ({@see ActionArea::markers()}; termíny, připomínání nabídek a potvrzení přijetí, #56), jinde jde šablona vždy na kartu.
     */
    public function name(): string;

    /** O čem zprávy oblasti jsou, jako doplnění „zprávy …“ v kanonické větě dohody „nikdy nezahajuj“ (#260 b3): „o penězích“. */
    public function about(): string;

    /** Slova oblasti pro otázku, co má platit, když si dvě dohody odporují (#2538). */
    public function words(): AreaWords;
}
