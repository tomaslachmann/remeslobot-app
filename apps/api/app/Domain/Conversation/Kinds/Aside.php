<?php

namespace App\Domain\Conversation\Kinds;

/**
 * Druh záznamu stranou řeči: co v rozhovoru není věta řemeslníka ani Báry. Krok, který Bára udělala sama mimo
 * rozhovor (třeba zpráva, kterou poslala zákazníkovi, #291), karta a výsledek karty (#1991), úkon řemeslníka v aplikaci (#2196). Model ho v historii
 * vidí (úkon v aplikaci vedle ní, {@see OutsideHistory}), ale do okna historie ani do prahu shrnutí se nepočítá: dávka připomínek ani karet tak řeč řemeslníka
 * z okna nevytlačí ani nespustí placené shrnutí. Každá skupina ({@see AsideGroup}) má v okně vlastní strop.
 * Vlastnost druhu, jádro se podle jména druhu nevětví ({@see EntryKinds::asides()}).
 */
interface Aside extends EntryKind
{
    /** Skupina se stropem, do které druh patří ({@see AsideGroup}). */
    public function group(): AsideGroup;
}
