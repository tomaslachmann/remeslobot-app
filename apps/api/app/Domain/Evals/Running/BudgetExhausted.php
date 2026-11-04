<?php

namespace App\Domain\Evals\Running;

use App\Domain\Ai\Calls\MicroUsd;
use RuntimeException;
use Throwable;

/**
 * Rozpočet eval běhu (`--max-cost`) nedovolí další volání modelu. Model se nezavolal; běh,
 * ve kterém k tomu došlo, se nepočítá a sada končí.
 */
final class BudgetExhausted extends RuntimeException
{
    public static function wouldExceed(int $spentMicroUsd, int $nextMicroUsd, int $limitMicroUsd): self
    {
        return new self(sprintf(
            'Rozpočet %s USD: utraceno %s USD a další útrata podle nejdražší dosavadní může být %s USD.',
            MicroUsd::format($limitMicroUsd), MicroUsd::format($spentMicroUsd), MicroUsd::format($nextMicroUsd),
        ));
    }

    public static function unpriced(): self
    {
        return new self('Model nemá v `ai.prices` ceník, rozpočet nejde hlídat.');
    }

    /** Je `$e` (nebo některá z jeho příčin) vyčerpaný rozpočet? Tah ho obalí do své chyby. */
    public static function in(Throwable $e): ?self
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof self) {
                return $cause;
            }
        }

        return null;
    }
}
