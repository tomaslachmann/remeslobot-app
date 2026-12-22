<?php

namespace App\Domain\Conversation\Kinds;

/**
 * Skupina záznamů stranou řeči ({@see Aside}): každá skupina má v okně vlastní strop, takže dávka kroků nevytlačí
 * karty a jejich výsledky (oporu částek) a naopak (#1991). Skupinu říká druh sám, jádro se podle druhu nevětví.
 */
enum AsideGroup
{
    /** Co Bára udělala sama mimo rozhovor (#291). */
    case Steps;

    /** Karty a jejich výsledky (#1991). */
    case Cards;

    /** Co řemeslník udělal přímo v aplikaci (#2196). */
    case AppActions;
}
