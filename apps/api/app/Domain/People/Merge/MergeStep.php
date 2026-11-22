<?php

namespace App\Domain\People\Merge;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\People\Actions\MergePersons;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\People\Person;
use App\Support\Registry\Named;

/**
 * Krok sloučení lidí (#1110): jedna doména, která odkazuje na člověka, převede svoje záznamy ze
 * sloučeného člověka na výsledný. Každá taková doména je modul za tímto rozhraním, registrovaný pod
 * {@see PeopleServiceProvider::MERGE_STEPS}; jádro sloučení ({@see MergePersons}) projde všechny kroky
 * a podle domény se nevětví.
 *
 * Krok přesouvá jen odkazy své domény, které v transakci sloučení vidí. Zápis přes staré ID souběžný se
 * sloučením (nebo po něm) krok neřeší: zápis domény zamkne člověka stráží {@see UnmergedPerson} dřív než
 * vlastní záznamy, počká na sloučení a odmítne se kódem `person_merged` (#1113), nebo se přesměruje na výsledného
 * (výjimky vyjmenované v {@see PersonMerge}: odchozí zpráva `QueueMessage`, nabídnuté časy `RecordTimeOffers`).
 */
interface MergeStep extends Named
{
    /**
     * Převede, co doména drží u `$from`, na `$into`, bez duplicit. Běží v transakci sloučení pod
     * zámky obou lidí (nejdřív sdílený zámek nastavení odchozích zpráv, pak lidé v pořadí podle ID);
     * vlastní zámky bere krok až po nich. Řádek `person_merges` (od `$from` do `$into`) už existuje,
     * krok na něj smí odkázat (původ verze dohody, #1111). Odmítnutí vrátí celé sloučení, nic se nezmění.
     *
     * @throws Rejection
     */
    public function merge(ActionContext $context, Person $from, Person $into): void;
}
