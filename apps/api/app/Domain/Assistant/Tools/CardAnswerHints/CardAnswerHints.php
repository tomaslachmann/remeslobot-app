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

    /** Jedna věta nástrojů, které zakládají kartu bez podpisu (#1810): odpovědět jde i větou, kartu hledat nemusí. TODO(#746): bez evalu. */
    public const string ON_CARD_OR_HERE = 'Řekni mu, že to má ke schválení; odpovědět může na kartě i tady větou, kartu hledat nemusí.';

    /** Věta nástrojů s kartou s podpisem (#1810): jen režim řemeslníka, žádost o podpis tedy vznikne s kartou. TODO(#1785): na telefonu bez podpisu zařízení (Android) Face ID ani kód nenabídne, věta tam neplatí. TODO(#746). */
    public const string IN_PHONE_SIGNED = 'Schválí to podpisem, který mu telefon nabídne sám, kartu hledat nemusí. Řekni mu jen: „'.self::IN_PHONE.'“';
}
