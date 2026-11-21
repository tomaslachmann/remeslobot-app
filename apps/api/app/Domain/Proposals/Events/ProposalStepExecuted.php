<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\Proposals\Commands\StepwiseCommand;

/**
 * Exekutor provedl krok `step` (od nuly) schváleného příkazu po krocích ({@see StepwiseCommand}) a další krok
 * čeká (#352, D7). Na tuhle událost exekutor provede další krok ve vlastní transakci; návrh vyřídí až po
 * posledním kroku nebo po prvním selhání.
 */
final class ProposalStepExecuted implements EventType
{
    public function name(): string
    {
        return 'proposal.step_executed';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'proposal';
    }

    public function payload(): array
    {
        return ['step' => Field::integer()];
    }
}
