<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures;

use App\Domain\Evals\EvalsServiceProvider;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Support\Registry\Named;
use Closure;
use InvalidArgumentException;

/**
 * Druh seedu databáze případu (klíč v `fixtures`): modul v podsložce `Fixtures/<Druh>`
 * registrovaný pod {@see EvalsServiceProvider::FIXTURES}. Seedy běží v pořadí registrace
 * (řemeslník a lidé před termíny a zprávami), každý jen přes doménové akce a `Inbox`, nikdy
 * zápisem do tabulek.
 */
interface Fixture extends Named
{
    /**
     * Začne seed rozhovor, tedy subjekt, nad kterým běží tahy (místnost zákazníka, rozhovor
     * řemeslníka)? Případ bez takového seedu odmítne načtení.
     */
    public function opensConversation(): bool;

    /**
     * Ověří konfiguraci z případu (při načtení, před voláním modelu) a vrátí seed.
     *
     * @return Closure(TurnWorld): void
     *
     * @throws InvalidArgumentException když konfigurace nemá tvar
     */
    public function prepare(mixed $config): Closure;
}
