<?php

namespace App\Domain\Proposals\Commands;

/**
 * Příkaz, jehož provedení vyprázdní i kartu, která ho spustila (výmaz člověka, #1568). Vyprázdněná karta jinak tah
 * v rozhovoru nespouští; u téhle řemeslník čeká, jak to dopadlo, takže ano. Jádro se podle jména příkazu nevětví.
 */
interface ErasesOwnCard extends DeferredCommand {}
