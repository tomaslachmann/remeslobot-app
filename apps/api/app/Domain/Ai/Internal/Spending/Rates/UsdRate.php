<?php

namespace App\Domain\Ai\Internal\Spending\Rates;

use App\Support\Time\LocalDate;
use InvalidArgumentException;

/**
 * Kurz USD z lístku ČNB: kolik tisícin koruny stojí `$amount` USD v den `$validOn`. Celá čísla,
 * aby převod útraty nezávisel na zaokrouhlení plovoucí čárky.
 */
final readonly class UsdRate
{
    /** Mikro-USD × tisíciny koruny → haléře: 10⁶ (mikro) × 10³ (tisíciny) / 10² (haléře). */
    private const int HALERS_DIVISOR = 10_000_000;

    public function __construct(
        public LocalDate $validOn,
        public int $amount,
        public int $rateMillicrowns,
    ) {
        if ($amount <= 0 || $rateMillicrowns <= 0) {
            throw new InvalidArgumentException('Kurz i množství musí být kladné.');
        }
    }

    /** Útrata v haléřích, zaokrouhlená na celý haléř (polovina nahoru). */
    public function halers(int $microUsd): int
    {
        if ($microUsd < 0) {
            throw new InvalidArgumentException('Útrata nemůže být záporná.');
        }
        $divisor = $this->amount * self::HALERS_DIVISOR;

        return intdiv($microUsd * $this->rateMillicrowns + intdiv($divisor, 2), $divisor);
    }
}
