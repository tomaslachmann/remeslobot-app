<?php

namespace App\Domain\Crystallization\Sentences;

use App\Domain\Crystallization\Block;

/**
 * Druh věty, který hotový blok porovná s daty firmy (ceník) a co nesedí, udělá nejasným slotem
 * s otázkou po domluvení (návrh §3.4). Kontrola běží po finálním průchodu a po každé odpovědi,
 * ne v živých oknech: stabilizátor je čistá funkce bez dat firmy. Porovnává jen strukturované
 * hodnoty, text nečte (ADR 0041). Čte ve firmě z kontextu.
 */
interface CheckedSentence extends SentenceKind
{
    /** Blok po kontrole; slot, který už otázku má, kontrola nechá. */
    public function checked(Block $block): Block;
}
