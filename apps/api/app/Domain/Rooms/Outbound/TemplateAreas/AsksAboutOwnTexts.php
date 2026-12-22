<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Rules\Kinds\MessageAreas;

/**
 * Oblast, ve které dohoda „zeptej se“ drží i zprávy v ní, které Bára píše zákazníkovi vlastními slovy, a řekne to ve větě
 * dohody ({@see MessageAreas::askingAbout()}). Povolení v oblasti je dál nepouští, na to je dohoda o zprávách. Dnes oblast
 * peněz (#1617; zakladatel 22. 12. 2026: „Ano, a říct to slovy (Doporučeno)“).
 */
interface AsksAboutOwnTexts extends TemplateArea
{
    /** O čem je dohoda „zeptej se“ v oblasti, jako doplnění „ve věcech …“. */
    public function askingAbout(): string;
}
