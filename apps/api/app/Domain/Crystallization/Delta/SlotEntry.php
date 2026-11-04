<?php

namespace App\Domain\Crystallization\Delta;

/**
 * Položka okna k jednomu slotu (`changes`, `corrections`, `questions`). Jádro s položkami pracuje
 * jen přes klíč slotu, takže nový druh položky stačí napsat jako další implementaci.
 */
interface SlotEntry
{
    /** Klíč slotu, ke kterému položka patří. */
    public string $slot { get; }

    /** Táž položka pod jiným klíčem slotu (jádro přeloží `tmp_id` nového řádku na `row_id`). */
    public function withSlot(string $slot): static;
}
