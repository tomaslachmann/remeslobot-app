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
     * Fakta jsou seznamy pod svým klíčem: klíč je jméno seznamu v kontextu tahu a nesmí se krýt s jeho ostatními klíči.
     *
     * @param  list<ConversationEntry>  $entries
     * @return array<string, array<string, mixed>> podle ID záznamu
     */
    public function facts(array $entries): array;
}
