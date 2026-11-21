<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Proposals\Execution\ProposalExecutor;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Odložený příkaz, který se provede po krocích (#352, rozhodnutí orchestrátora 22. 11. 2026, D7): schválení
 * nese přesně schválené kroky v pořadí a exekutor ({@see ProposalExecutor}) provede každý jako samostatný
 * odložený příkaz ve vlastní transakci. Sám se neprovádí: exekutor místo něj provádí jeho kroky.
 */
interface StepwiseCommand extends DeferredCommand
{
    /**
     * Kroky z ověřeného vstupu, v pořadí provedení.
     *
     * @param  array<string, mixed>  $input
     * @return non-empty-list<CommandCall>
     */
    public function steps(array $input): array;
}
