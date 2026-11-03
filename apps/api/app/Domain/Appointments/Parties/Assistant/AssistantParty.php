<?php

namespace App\Domain\Appointments\Parties\Assistant;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Appointments\Proposer;
use App\Domain\Appointments\Side;
use App\Domain\Jobs\Job;

/**
 * Parťák: podrží čas za zákazníka (termín čeká na řemeslníka), jen z kalendáře. Za žádnou
 * stranu nepotvrzuje ani nemění (pevná hranice: nikdy nedomluví termín za řemeslníka).
 */
final readonly class AssistantParty implements Party
{
    public function name(): string
    {
        return ActorKind::Assistant->value;
    }

    public function side(): ?Side
    {
        return null;
    }

    public function proposer(): Proposer
    {
        return Proposer::Assistant;
    }

    public function offersFromCalendar(): bool
    {
        return true;
    }

    public function authorize(Actor $actor, Job $job): void {}

    public function notifiesTradesman(): bool
    {
        return false;
    }
}
