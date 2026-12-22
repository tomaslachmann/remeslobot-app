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
     * Fakta pro Báru o tom, co řemeslník udělal: co a čeho se to týká. Kdo to udělal a kdy, doplní jádro pro všechny
     * typy stejně; typ to nevrací a přepsat to neumí. Volá se při zápisu záznamu (událost bez faktů ho nedostane) a pak při každém
     * čtení rozhovoru, pro všechny události typu najednou, ve firmě událostí.
     *
     * Závazně (hlídá `tests/Arch/TellsConversationTest`):
     * - Čte jen payload události: typ nemá konstruktor a nesahá do databáze, na Eloquent ani do kontejneru. Popisuje tak
     *   tehdejší úkon, ne dnešní stav agregátu, a nevrátí osobní údaj, protože ten schéma payloadu nepustí.
     * - Nepřihlašuje se typ z `Domain/Conversation` ani `Domain/Proposals`: zpráva řemeslníka i jeho odpověď na kartu
     *   v rozhovoru záznam už mají a Bára by se o nich dozvěděla dvakrát.
     *
     * Závazně (hlídá review):
     * - Nevyhazuje výjimku. O události, o které nemá co říct (netýká se rozhovoru), ve výsledku nic není.
     * - V jedné dávce dostane i starší verze svého payloadu ({@see StoredEvent::$version}): záznam o nich v rozhovoru
     *   zůstává. Pole, které stará verze nemá, vynechá; když bez něj úkon popsat nejde, o události nic neřekne.
     * - Žádná jména ani jiné osobní údaje, jen ID a neosobní údaje: fakta jdou i do podkladu shrnutí rozhovoru, kam
     *   výmaz člověka nedosáhne (#296). Ani částky: kontrola odpovědi je v historii jako oporu nemá.
     * - Data, žádné věty ani pokyny.
     * - Úkon, který mění den nebo věc, o které mohla Bára už mluvit, to řekne pod `affects` jako seznamy pod jménem
     *   (`['days' => ['2026-11-12']]`): jádro je dá ke vstupu dalšího tahu, ať si je Bára přečte nástrojem a neopakuje
     *   starší větu (#2241). Typ, který nic takového nemění (nový člověk), klíč nevrací.
     *
     * @param  list<StoredEvent>  $events  události tohoto typu
     * @return array<string, array<string, mixed>> neprázdná fakta podle ID události
     */
    public function toldFacts(array $events): array;
}
