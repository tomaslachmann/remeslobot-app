<?php

namespace App\Domain\Evals\Kinds\Turn\Background;

use Closure;
use RuntimeException;

/**
 * Opakuje kolo práce, dokud kolo nic neudělá (pojistka proti zacyklení práce na pozadí).
 * Nejvýš `$max` kol smí něco udělat; kolo po nich, které už nic neudělá, potvrdí, že práce
 * došla. Poslední povolené kolo tedy práci dokončit smí; chyba je, až když pracuje i kolo po něm.
 */
final class Rounds
{
    /**
     * @param  Closure(): int  $round  kolik práce kolo udělalo
     * @param  string  $stuck  text chyby; `%d` = `$max`
     * @return int kolik práce udělala všechna kola
     *
     * @param-immediately-invoked-callable $round
     */
    public static function untilIdle(int $max, Closure $round, string $stuck): int
    {
        $total = 0;

        for ($worked = 0; ($done = $round()) > 0; $worked++) {
            if ($worked >= $max) {
                throw new RuntimeException(sprintf($stuck, $max));
            }
            $total += $done;
        }

        return $total;
    }
}
