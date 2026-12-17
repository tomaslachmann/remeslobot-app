<?php

namespace App\Domain\Ai\Calls;

use App\Domain\Ai\Prompt;
use Closure;
use LogicException;

/**
 * Místo, kde se k portu připojuje {@see CallMeter} (singleton modulu AI). Bez připojeného
 * měřiče se nic neděje; připojený platí jen po dobu {@see self::during()}, takže port, který
 * někdo sestavil dřív, měří stejně jako nový.
 *
 * Měřičů smí běžet víc naráz, každý dostane každé volání (eval sada měří celou sadu a uvnitř
 * ní tah parťáka svoji útratu, #196). Týž měřič dvakrát připojit nejde: počítal by volání dvakrát.
 */
final class CallMeters
{
    /** @var list<CallMeter> */
    private array $active = [];

    /**
     * Pustí `$work` s připojeným měřičem a pak ho odpojí, i když `$work` selže.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @param-immediately-invoked-callable $work
     */
    public function during(CallMeter $meter, Closure $work): mixed
    {
        if (in_array($meter, $this->active, true)) {
            throw new LogicException('Měřič volání modelu už je připojený.');
        }
        $this->active[] = $meter;

        try {
            return $work();
        } finally {
            $this->active = array_values(array_filter($this->active, fn (CallMeter $active) => $active !== $meter));
        }
    }

    public function admit(Prompt $prompt): void
    {
        foreach ($this->active as $meter) {
            $meter->admit($prompt);
        }
    }

    public function measured(Prompt $prompt, CallMeasurement $call): void
    {
        foreach ($this->active as $meter) {
            $meter->measured($prompt, $call);
        }
    }
}
