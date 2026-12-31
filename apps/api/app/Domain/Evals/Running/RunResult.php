<?php

namespace App\Domain\Evals\Running;

/**
 * Výsledek jednoho běhu případu: nesplněné kontroly (prázdné = prošel) a podrobnosti do reportu.
 */
final readonly class RunResult
{
    /**
     * @param  list<string>  $failures  popis každé nesplněné kontroly
     * @param  array<string, mixed>  $details  co běh ukázal (text, volané nástroje, poslední zpráva …)
     * @param  array<string, list<bool>>  $metrics  pojmenované metriky, které spočítal kód ({@see CaseMeasurements})
     */
    public function __construct(
        public array $failures,
        public array $details = [],
        public array $metrics = [],
    ) {}

    public function passed(): bool
    {
        return $this->failures === [];
    }
}
