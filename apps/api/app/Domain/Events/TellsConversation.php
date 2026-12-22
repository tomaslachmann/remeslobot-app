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
     * Fakta pro Báru o tom, co řemeslník udělal: co, kdy a čeho se to týká. Volá se při zápisu záznamu (událost bez faktů
     * ho nedostane) a pak při každém čtení rozhovoru, pro všechny události typu najednou, ve firmě událostí.
     *
     * Závazně:
     * - Nevyhazuje výjimku. O události, o které nemá co říct (netýká se rozhovoru, agregát už není), ve výsledku nic není.
     * - Popisuje tehdejší úkon z payloadu události. Dnešní stav agregátu za tehdejší nevydává: od úkonu se mohl změnit.
     * - Žádné osobní údaje ani jména, jen ID a neosobní údaje: fakta jdou i do podkladu shrnutí rozhovoru, kam výmaz
     *   člověka nedosáhne (#296). Ani částky: kontrola odpovědi je v historii jako oporu nemá.
     * - Data, žádné věty ani pokyny.
     * - Registrace zakládá firmu, členství a výchozí dohody také za řemeslníka bez stropu ({@see StoredEvent::$direct}).
     *   Typ, který vzniká i tam, to pozná z události a nic o ní neřekne.
     *
     * @param  list<StoredEvent>  $events  události tohoto typu
     * @return array<string, array<string, mixed>> neprázdná fakta podle ID události
     */
    public function toldFacts(array $events): array;
}
