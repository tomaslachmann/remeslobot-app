<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\Kinds\MessageAreas;

/**
 * Oblast, jejíž věta dohody „zeptej se“ jmenuje i zprávy, které Bára píše zákazníkovi vlastními slovy
 * ({@see MessageAreas::askingAbout()}). Drží je „zeptej se“ v každé oblasti ({@see AutonomyKind::heldTopic()}), tady to říká
 * i věta. Povolení v oblasti je dál nepouští, na to je dohoda o zprávách ({@see MessageAreas::grantsOwnTexts()}). Dnes oblast peněz (#1617; zakladatel 22. 12. 2026: „Ano, a říct to slovy (Doporučeno)“).
 */
interface AsksAboutOwnTexts extends TemplateArea
{
    /** O čem je dohoda „zeptej se“ v oblasti, jako doplnění „ve věcech …“. */
    public function askingAbout(): string;
}
