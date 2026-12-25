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

    /** Řádek markdownové tabulky pro scénář `$scenario`. */
    public function row(string $scenario): string
    {
        $checks = count($this->purposes) - $this->rounds;

        return sprintf('| %s | %d + %d | %d | %d | %d | %d | %d | %d | %d | %.0f ms | %d ms |', $scenario, $this->rounds, $checks, $this->queries,
            $this->contextQueries, $this->toolQueries, $this->checkQueries, $this->deliveryQueries, $this->turnCharacters, $this->checkCharacters, $this->harnessMs, $this->toolMs);
    }
}
