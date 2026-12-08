<?php

namespace App\Domain\Actions\Risk;

/**
 * Výslovná deklarace typu akce „bez oblasti“ (#1613): akci na povolení ({@see ConfirmUntilGranted\ConfirmUntilGranted},
 * {@see RequestUntilGranted\RequestUntilGranted}) žádná dohoda o samostatnosti nepustí a rozhodne o ní třída rizika jako
 * bez povolení (vždy karta). Žádná oblast ji nemá mezi značkami, takže ji registr {@see ActionAreas} čte jako typ bez
 * oblasti; architektonický test hlídá, že každá akce na povolení deklaruje oblast, nebo tuhle značku.
 *
 * Zakladatel 25. 11. 2026 (#1613): změna ceníku a mazání „Vždy kartou s Face ID“, i po povolení peněz.
 */
interface WithoutArea {}
