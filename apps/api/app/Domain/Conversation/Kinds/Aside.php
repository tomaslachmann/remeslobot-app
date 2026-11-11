<?php

namespace App\Domain\Conversation\Kinds;

/**
 * Druh záznamu stranou řeči: co Bára udělala sama mimo rozhovor s řemeslníkem (krok, třeba zpráva, kterou
 * poslala zákazníkovi, #291). Model ho v historii vidí, ale do okna historie ani do prahu shrnutí se
 * nepočítá: dávka připomínek tak řeč řemeslníka z okna nevytlačí ani nespustí placené shrnutí.
 * Vlastnost druhu, jádro se podle jména druhu nevětví ({@see EntryKinds::asides()}).
 */
interface Aside extends EntryKind {}
