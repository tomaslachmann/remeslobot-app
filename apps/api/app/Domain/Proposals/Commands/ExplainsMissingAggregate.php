<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Actions\Rejection;

/**
 * Příkaz, který pro agregát, jenž mezitím zmizel (koncept dokladu zahodil `discard_draft`, #1514), řekne vlastní
 * odmítnutí místo obecného `not_found` („Záznam neexistuje nebo patří jiné firmě.“). Exekutor návrhů se podle
 * příkazu nevětví, zeptá se modulu (#1874).
 */
interface ExplainsMissingAggregate extends DeferredCommand
{
    /** Odmítnutí (kód a věta pro řemeslníka), kterým karta skončí, když agregát příkazu neexistuje. */
    public function missingAggregate(): Rejection;
}
