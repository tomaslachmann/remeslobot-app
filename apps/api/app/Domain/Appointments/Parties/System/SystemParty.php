<?php

namespace App\Domain\Appointments\Parties\System;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Appointments\Proposer;
use App\Domain\Appointments\Side;
use App\Domain\Jobs\Job;

/** Systém (časovače): žádná strana, termín nezakládá, jen pouští lhůty a připomínky. */
final readonly class SystemParty implements Party
{
    public function name(): string
    {
        return ActorKind::System->value;
    }

    public function side(): ?Side
    {
        return null;
    }

    public function proposer(): ?Proposer
    {
        return null;
    }

    public function offersFromCalendar(): bool
    {
        return false;
    }

    public function authorize(Actor $actor, Job $job): void {}

    public function notifiesTradesman(): bool
    {
        return false;
    }
}
