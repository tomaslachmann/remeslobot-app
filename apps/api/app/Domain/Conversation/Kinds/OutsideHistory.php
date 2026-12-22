<?php

namespace App\Domain\Conversation\Kinds;

use App\Domain\Conversation\ConversationEntry;

/**
 * Druh záznamu o něčem, co se stalo mimo rozhovor a nikdo to v něm neřekl: model ho v historii tahu nedostane jako záznam
 * s autorem, ale jeho fakta ({@see EntryFacts}) ve vlastním seznamu pod jejich klíčem, hned za historií. Záznam historie
 * je pro model věta nebo krok někoho z rozhovoru; úkon řemeslníka v aplikaci mezi nimi četl jako svůj a připsal si ho,
 * ať u něj stál kterýkoli autor (přehrání živé zkoušky #2174). Kdo záznam píše ({@see EntryKind::author()}), co spouští
 * tah a čí slova to jsou, se tím nemění. Shrnutí rozhovoru ho dostává stejným dělením jako tah; věta o změnách úkon
 * nenese vůbec, není to věc dne ({@see NotAThing}). Vlastnost druhu, jádro se podle jména druhu nevětví
 * ({@see EntryKinds::outsideHistory()}).
 */
interface OutsideHistory extends EntryFacts
{
    /**
     * Pole položky seznamu: čeho se to, co se stalo, týká (dny, později věci), jako seznamy pod jménem. Co o tom Bára řekla
     * nebo přečetla dřív, už nemusí platit. Jádro to za všechny položky sjednotí a dá ke vstupu tahu pod klíč seznamu
     * s {@see self::AFFECTS_SUFFIX}: jen u položky v seznamu za historií starší vlastní větu o tom dni opakovala (přehrání
     * #2241, kolo 3). Dostane to jen model tahu, věta o změnách ani kontrola odpovědi ne. Říká to ten, kdo fakta skládá;
     * položka bez něj se k vstupu nedostane.
     */
    public const string AFFECTS = 'affects';

    public const string AFFECTS_SUFFIX = '_affects';

    /**
     * Fakta jsou seznamy pod svým klíčem: klíč je jméno seznamu v kontextu tahu a nesmí se krýt s jeho ostatními klíči.
     *
     * @param  list<ConversationEntry>  $entries
     * @return array<string, array<string, mixed>> podle ID záznamu
     */
    public function facts(array $entries): array;
}
