<?php

namespace App\Domain\Events;

/**
 * Konzument logu událostí (Hlídač, push, projekce; ADR 0038). Každý je vlastní třída
 * v podsložce modulu, kterému patří, a modul ho registruje pod {@see EventsServiceProvider::CONSUMERS}.
 * Pouští ho {@see EventConsumers}.
 */
interface Consumer
{
    /** Stálé jméno kurzoru v `event_consumers`; změna jména znamená nový kurzor od začátku logu. */
    public function name(): string;

    /**
     * Zpracuje jednu událost. Běží v `CompanyContext::run()` firmy události, v téže transakci,
     * ve které se posune kurzor: zápis do databáze (i přes `Actions::run`) se commitne s ním,
     * nebo s ním zmizí. Výjimka vrátí obojí a událost se zpracuje znovu při dalším běhu.
     * Účinek mimo databázi (push) se zopakovat může, proto ho klíčuj ID události.
     * Událost, která konzumenta nezajímá, prostě přejde.
     */
    public function handle(StoredEvent $event): void;
}
