<?php

namespace App\Domain\Ai\Internal\Spending\Rates;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\ExactAmount;
use App\Support\Time\LocalDate;
use InvalidArgumentException;
use OverflowException;

/**
 * Kurz USD z lístku ČNB: kolik tisícin koruny stojí `$amount` USD v den `$validOn`. Celá čísla,
 * aby převod útraty nezávisel na zaokrouhlení plovoucí čárky.
 */
final readonly class UsdRate
{
    /** Mikro-USD × tisíciny koruny → haléře: 10⁶ (mikro) × 10³ (tisíciny) / 10² (haléře). */
    private const int HELLERS_DIVISOR = 10_000_000;

    public function __construct(
        public LocalDate $validOn,
        public int $amount,
        public int $rateMillicrowns,
    ) {
        if ($amount <= 0 || $rateMillicrowns <= 0) {
            throw new InvalidArgumentException('Kurz i množství musí být kladné.');
        }
    }

    /** Útrata v haléřích, zaokrouhlená na celý haléř polovinou nahoru ({@see ExactAmount::mulDiv()}). */
    public function hellers(int $microUsd): int
    {
        if ($microUsd < 0) {
            throw new InvalidArgumentException('Útrata nemůže být záporná.');
        }

        try {
            return ExactAmount::mulDiv($microUsd, $this->rateMillicrowns, $this->amount * self::HELLERS_DIVISOR);
        } catch (Rejection $e) {
            // Útrata za model se do `bigint` haléřů vejde vždy; přetečení je chyba dat, ne odmítnutí uživateli.
            throw new OverflowException('Útrata v haléřích se nevejde do bigint.', previous: $e);
        }
    }

    /** Leží kurz za jeden USD v pásmu `$minCrowns` až `$maxCrowns` korun (včetně)? */
    public function withinCrownsPerUsd(int $minCrowns, int $maxCrowns): bool
    {
        return $this->rateMillicrowns >= $minCrowns * 1000 * $this->amount
            && $this->rateMillicrowns <= $maxCrowns * 1000 * $this->amount;
    }
}
