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
     */
    public function __construct(
        public array $failures,
        public array $details = [],
    ) {}

    public function passed(): bool
    {
        return $this->failures === [];
    }
}
