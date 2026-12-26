<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Rules\Kinds\MessageAreas;

/**
 * Oblast, jejíž dohoda o samostatnosti pokrývá jiné zprávy než zákaz „nikdy nezahajuj“ v téže oblasti
 * ({@see TemplateArea::about()}): věta dohody a její popis pro model ji pak jmenují tímhle ({@see MessageAreas::autonomyAbout()}).
 * Třeba oblast zpráv: samostatnost v ní pustí jen zprávy vlastními slovy a potvrzení přijetí (užší oblast, #56), ostatní
 * šablony jdou dál kartou (zakladatel 14. 12. 2026: „Jen vlastní zprávy Báry (Doporučeno)“), kdežto zákaz drží všechny
 * zprávy o ostatním. Doplnění, které končí vedlejší větou, nese i čárku za ní; výčet oblastí pro model ji vynechá.
 */
interface DescribesAutonomy
{
    /** O čem je dohoda o samostatnosti v oblasti, jako doplnění „ve věcech …“: „o zprávách zákazníkům vlastními slovy“. */
    public function autonomyAbout(): string;
}
