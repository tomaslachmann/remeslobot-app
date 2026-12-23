<?php

namespace App\Domain\People\Erasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\People\Person;
use App\Support\Registry\Named;

/**
 * Krok výmazu člověka (#296, ADR 0040): jedna doména, která o člověku něco drží, smaže nebo vyprázdní svoje záznamy.
 * Každá taková doména je modul za tímto rozhraním, registrovaný pod {@see PeopleServiceProvider::ERASURE_STEPS};
 * jádro výmazu ({@see ErasePerson}) projde všechny kroky a podle domény se nevětví.
 *
 * Na pořadí kroků záleží jen u zámků. Krok, jehož zámky musí jít před ostatními, je bere předem
 * ({@see LocksBeforeErasure}). Krok návrhů zamyká návrhy a musí běžet po krocích, které zamykají zakázky, nabídky,
 * termíny a náklady v {@see self::erase()}: schválený příkaz nad nimi drží svůj řádek a teprve pak se vyřizuje jeho
 * návrh. Dnes to drží pořadí registrace providerů; hlídá ho `ErasureStepOrderTest`.
 */
interface ErasureStep extends Named
{
    /**
     * Smaže, co doména o člověku drží. Běží v transakci výmazu pod zámkem `FOR UPDATE` všech `$personIds`; vlastní
     * zámky bere krok až po nich. Člověk má ještě jméno i identifikátory (hashe kontaktů se počítají z jeho čísel,
     * #236), vyprázdní je jádro až po všech krocích. Vystavené doklady krok nemění. Odmítnutí vrátí celý výmaz.
     *
     * @param  non-empty-list<string>  $personIds  ID člověka a všech, kteří se do něj sloučili: starší záznamy nesou jejich ID
     *
     * @throws Rejection
     */
    public function erase(ActionContext $context, Person $person, array $personIds): void;
}
