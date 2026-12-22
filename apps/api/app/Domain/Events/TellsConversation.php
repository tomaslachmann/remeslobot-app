<?php

namespace App\Domain\Events;

/**
 * Typ události, o které se má Bára dozvědět v rozhovoru, když ji řemeslník způsobil sám v aplikaci, mimo kartu
 * (ADR 0049 zásada 10, #2196). Přihlášení stačí: záznam do rozhovoru píše jeden konzument pro všechny typy a podle
 * druhu události se nevětví. Úkon Báry ani příkaz schválené karty záznam nedostane, o těch Bára ví odjinud.
 */
interface TellsConversation extends EventType
{
    /**
     * Fakta pro Báru o tom, co řemeslník udělal: co a čeho se to týká. Kdy to bylo, doplní jádro z události pro všechny
     * typy stejně, typ čas úkonu nevrací. Volá se při zápisu záznamu (událost bez faktů ho nedostane) a pak při každém
     * čtení rozhovoru, pro všechny události typu najednou, ve firmě událostí.
     *
     * Závazně (hlídá `tests/Arch/TellsConversationTest`):
     * - Čte jen payload události: typ nemá konstruktor a nesahá do databáze, na Eloquent ani do kontejneru. Popisuje tak
     *   tehdejší úkon, ne dnešní stav agregátu, a nevrátí osobní údaj, protože ten schéma payloadu nepustí.
     * - Přihlásit se smí jen typ ze seznamu v tom testu.
     *
     * Závazně (hlídá review):
     * - Nevyhazuje výjimku. O události, o které nemá co říct (netýká se rozhovoru), ve výsledku nic není.
     * - V jedné dávce dostane i starší verze svého payloadu ({@see StoredEvent::$version}): záznam o nich v rozhovoru
     *   zůstává. Pole, které stará verze nemá, vynechá; když bez něj úkon popsat nejde, o události nic neřekne.
     * - Žádná jména ani jiné osobní údaje, jen ID a neosobní údaje: fakta jdou i do podkladu shrnutí rozhovoru, kam
     *   výmaz člověka nedosáhne (#296). Ani částky: kontrola odpovědi je v historii jako oporu nemá.
     * - Data, žádné věty ani pokyny.
     * - Registrace zakládá firmu, členství a výchozí dohody také za řemeslníka bez stropu ({@see StoredEvent::$direct}).
     *   Typ, který vzniká i tam, se do #2201 přihlásit nesmí.
     *
     * @param  list<StoredEvent>  $events  události tohoto typu
     * @return array<string, array<string, mixed>> neprázdná fakta podle ID události
     */
    public function toldFacts(array $events): array;
}
