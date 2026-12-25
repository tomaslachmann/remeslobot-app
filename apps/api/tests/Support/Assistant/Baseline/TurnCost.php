<?php

namespace Tests\Support\Assistant\Baseline;

/** Co stál jeden tah řemeslníka ({@see TurnMeter}); pořadí vlastností je pořadí sloupců tabulky v mapě jádra. */
final readonly class TurnCost
{
    /**
     * @param  list<string>  $purposes  účely volání modelu tahu v pořadí (`model_calls`)
     */
    public function __construct(
        public int $rounds,
        public array $purposes,
        public int $queries,
        public int $contextQueries,
        public int $toolQueries,
        public int $checkQueries,
        public int $deliveryQueries,
        public int $turnCharacters,
        public int $checkCharacters,
        public float $harnessMs,
        public int $toolMs,
    ) {}

    /**
     * Odečte sjednocení intervalů modelu. Latence se zaokrouhluje na ms, proto ji ořízneme na konec tahu.
     *
     * @param  list<array{float, int}>  $intervals  začátek od startu tahu a délka volání v ms
     */
    public static function harnessMs(float $duration, array $intervals): float
    {
        sort($intervals);
        $end = 0.0;
        $harness = 0.0;
        foreach ($intervals as [$start, $latency]) {
            $harness += max(0.0, min($duration, $start) - $end);
            $end = max($end, $start + $latency);
        }

        return $harness + max(0.0, $duration - $end);
    }

    /** Řádek markdownové tabulky pro scénář `$scenario`. */
    public function row(string $scenario): string
    {
        $checks = count($this->purposes) - $this->rounds;

        return sprintf('| %s | %d + %d | %d | %d | %d | %d | %d | %d | %d | %.0f ms | %d ms |', $scenario, $this->rounds, $checks, $this->queries,
            $this->contextQueries, $this->toolQueries, $this->checkQueries, $this->deliveryQueries, $this->turnCharacters, $this->checkCharacters, $this->harnessMs, $this->toolMs);
    }
}
