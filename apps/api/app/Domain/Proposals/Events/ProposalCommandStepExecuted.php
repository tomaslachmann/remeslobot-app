<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\Proposals\Commands\StepwiseCommand;

/**
 * Exekutor provedl krok příkazu `step` (od nuly) schváleného příkazu po krocích ({@see StepwiseCommand}) a další
 * krok příkazu čeká (#352, D7). Na tuhle událost exekutor provede další krok příkazu ve vlastní transakci; návrh
 * vyřídí až po posledním kroku příkazu nebo po prvním selhání. Krok příkazu není krok deníku (`CONTEXT.md`).
 */
final class ProposalCommandStepExecuted implements EventType
{
    public function name(): string
    {
        return 'proposal.command_step_executed';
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
