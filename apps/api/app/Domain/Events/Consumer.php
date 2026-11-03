<?php

namespace App\Domain\Events;

/**
 * Konzument logu událostí (Hlídač, push, projekce; ADR 0038). Každý je vlastní třída
 * v podsložce modulu, kterému patří, a modul ho registruje pod {@see EventsServiceProvider::CONSUMERS}.
 * Pouští ho {@see EventConsumers}.
 *
 * Pořadí událostí platí uvnitř jedné transakce; mezi transakcemi nemusí odpovídat příčině
 * (událost pozdější transakce může přijít dřív). Konzument proto stav čte z tabulek a záznam,
 * na který událost odkazuje, si ověří, místo aby spoléhal na to, že předchozí události už viděl.
 */
interface Consumer
{
    /** Stálé jméno kurzoru v `event_consumers`; změna jména znamená nový kurzor. */
    public function name(): string;

    /** Odkud začne, když ještě kurzor nemá. */
    public function startsAt(): StartFrom;

    /**
     * Zpracuje jednu událost. Běží v `CompanyContext::run()` firmy události, v téže transakci,
     * ve které se na konci posune kurzor: zápis do databáze (i přes `Actions::run`) se commitne
     * s ním, nebo s ním zmizí. Výjimka vrátí obojí; po opakovaném selhání se pozastaví jen tato firma a její události se později zkusí v původním pořadí.
     *
     * Jen krátká práce v databázi: transakce, která zapisuje, drží hranici čtení všem
     * konzumentům. Účinky mimo databázi (push, volání modelu) patří do jobu odeslaného po
     * commitu (`afterCommit`) a klíčovaného ID události, protože se po pádu můžou zopakovat.
     * Událost, která konzumenta nezajímá, prostě přejde.
     */
    public function handle(StoredEvent $event): void;
}
