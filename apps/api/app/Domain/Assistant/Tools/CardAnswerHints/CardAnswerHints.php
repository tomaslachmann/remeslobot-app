<?php

namespace App\Domain\Assistant\Tools\CardAnswerHints;

/**
 * Věty pro model o tom, jak řemeslník kartu, kterou nástroj založil, schválí (#1810). Sdílí je nástroje, které zakládají
 * kartu; nepatří nástroji `answer_card`, který na kartu odpovídá.
 */
final readonly class CardAnswerHints
{
    /** Co Bára řekne, když souhlas s kartou s podpisem čeká na podpis v telefonu (#1810; schvaluje zakladatel). */
    public const string IN_PHONE = 'Potvrď mi to ještě v telefonu.';

    /**
     * Věta popisů nástrojů, které zakládají kartu bez podpisu (#1810): odpovědět jde i větou. Stojí za větou popisu „…až po
     * jeho souhlasu“, proto ji neopakuje (review #2153 L4). Bez slovníku mechaniky a bez pokynu, co říct (rozhodnutí
     * zakladatele 9. 12. 2026; co říct, stojí jednou v pokynu režimu). TODO(#746): bez evalu.
     */
    public const string ON_CARD_OR_HERE = 'Stačí, když ano řekne řemeslník v rozhovoru.';

    /**
     * Věta popisů nástrojů s kartou s podpisem (#1810), za větou „…až po jeho souhlasu“ (L4): jen režim řemeslníka, žádost o podpis tedy vznikne s kartou. Jestli
     * konkrétní karta podpis chce, řekne výsledek z dat karty (`WaitingStepNote`). TODO(#1785): na telefonu bez podpisu
     * zařízení (Android) Face ID ani kód nenabídne, věta tam neplatí. TODO(#746).
     */
    public const string IN_PHONE_SIGNED = 'Své ano řemeslník potvrdí v telefonu (Face ID nebo kód).';
}
