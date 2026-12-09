<?php

namespace App\Domain\Proposals\Execution;

use App\Domain\Actions\RejectedMissingAggregate;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\ExplainsMissingAggregate;
use Closure;

/**
 * Provedení schváleného příkazu nad agregátem, který mezitím zmizel (#1874, nález z #1872). `Actions::run` odmítnutí
 * `not_found` zapíše a pustí {@see RejectedMissingAggregate} (404 pro API); exekutor by na ní spadl, karta by zůstala
 * bez výsledku a konzument by se opakoval. Karta místo toho dostane zapsané odmítnutí: výsledek `failed`, nic dalšího
 * se neprovede. Příkaz s vlastní větou ({@see ExplainsMissingAggregate}) ji dá místo obecné, jen když chyběl jeho cíl.
 *
 * Jen tahle výjimka: jiná `ModelNotFoundException` (vyhledání mimo akci) je chyba programu a přechodná chyba
 * (databáze, síť) se má opakovat, obě dál vrátí transakci konzumenta.
 */
final class MissingAggregateRejection
{
    /**
     * @param  Closure(): Result  $run  provedení příkazu
     */
    public static function of(DeferredCommand $command, ApprovedCommand $approved, Closure $run): Result
    {
        try {
            return $run();
        } catch (RejectedMissingAggregate $missing) {
            $own = $command instanceof ExplainsMissingAggregate ? $command->missingAggregate($missing, $approved->input) : null;
            $recorded = $missing->rejection;

            // Bez odkazu na záznam odmítnutí: opakované doručení zapíše nové odmítnutí s jiným ID a krok deníku
            // vyřízení by pod svým klíčem kolidoval (IdempotencyKeyConflict); věta a kód stačí.
            return $own === null ? new Result($recorded->outcome, null, $recorded->data, $recorded->reason) : Result::rejected($own);
        }
    }
}
