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
     * Fakta pro Báru o tom, co řemeslník udělal: co, kdy a čeho se to týká. Data, ne věty ani pokyny. Čtou se až při čtení
     * rozhovoru, ve firmě události; do rozhovoru se nekopírují. `null` = událost rozhovoru nic neříká.
     *
     * @return array<string, mixed>|null
     */
    public function toldFacts(StoredEvent $event): ?array;
}
