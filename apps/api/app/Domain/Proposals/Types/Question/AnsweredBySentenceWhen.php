<?php

namespace App\Domain\Proposals\Types\Question;

/**
 * Obsah otázky, na který smí Bára za řemeslníka odpovědět podle jeho věty jen tehdy, když karta nese volby, které věta
 * umí vybrat (#1522; zakladatel 22. 12. 2026: volby karty o platbě „(nebo věta)“). Stejná cesta jako u značky
 * {@see AnsweredBySentence} (`answer_card`, ADR 0049), jen o ní rozhoduje obsah karty, ne druh obsahu: předání se
 * jinak zavírá v rozhovoru jeho vlastními slovy (#616) a tak to zůstává.
 */
interface AnsweredBySentenceWhen
{
    /**
     * Vyřizuje se karta s obsahem `$payload` větou jako ťuknutím?
     *
     * @param  array<string, mixed>  $payload  ověřený obsah
     */
    public function answeredBySentence(array $payload): bool;
}
