<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Actions\RejectedMissingAggregate;
use App\Domain\Actions\Rejection;

/**
 * Příkaz, který pro svůj cíl, jenž mezitím zmizel (koncept dokladu zahodil `discard_draft`, #1514), řekne vlastní
 * odmítnutí místo obecného `not_found` („Záznam neexistuje nebo patří jiné firmě.“). Exekutor návrhů se podle
 * příkazu nevětví, zeptá se modulu (#1874).
 */
interface ExplainsMissingAggregate extends DeferredCommand
{
    /**
     * Odmítnutí (kód a věta pro řemeslníka), kterým karta skončí, když chyběl cíl příkazu ze vstupu `$input`; `null`,
     * když chyběl jiný záznam ({@see RejectedMissingAggregate::concerns()}) a platí obecné zapsané odmítnutí.
     *
     * @param  array<string, mixed>  $input
     */
    public function missingAggregate(RejectedMissingAggregate $missing, array $input): ?Rejection;
}
