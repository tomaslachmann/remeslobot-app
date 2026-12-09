<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Provedení schváleného příkazu nad agregátem, který mezitím zmizel (koncept dokladu zahodil `discard_draft`, #1514).
 * `Actions::run` pro neexistující agregát pustí `ModelNotFoundException` (404 pro API); exekutor návrhů by na ní
 * spadl a karta by zůstala bez výsledku, spotřebitel by se opakoval. Karta má dostat odmítnutí stejného druhu jako
 * „koncept se změnil“: výsledek `failed` a větu, proč to nešlo. Obecná oprava exekutoru pro každý příkaz je mimo
 * tenhle zásah; tady jen cesta dokladů.
 */
final class MissingAggregateRejection
{
    /**
     * @param  Closure(): Result  $run  provedení akce příkazu
     * @param  string  $code  kód odmítnutí příkazu (jako u jeho ostatních odmítnutí)
     * @param  string  $reason  věta pro řemeslníka, proč se nic neprovedlo
     */
    public static function of(Closure $run, string $code, string $reason): Result
    {
        try {
            return $run();
        } catch (ModelNotFoundException) {
            return new Result(Outcome::Rejected, null, ['code' => $code], $reason);
        }
    }
}
