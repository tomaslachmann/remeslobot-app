<?php

namespace App\Domain\Drawer\Records;

/**
 * Výslovná značka druhu záznamu, který zatím nic nevyřazuje: {@see RecordKind::excluded()} vrací
 * dotaz beze změny a druh říká proč. Bez značky musí `excluded()` dotaz zužovat; mlčky prázdná
 * hranice neprojde sestavením registru ({@see RecordKinds}).
 */
interface NothingToExclude
{
    /** Proč druh nic nevyřazuje (česky, pro člověka, který hranici kontroluje); nesmí být prázdné. */
    public function nothingToExcludeBecause(): string;
}
