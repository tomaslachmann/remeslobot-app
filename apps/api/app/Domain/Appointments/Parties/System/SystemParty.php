<?php

namespace App\Domain\Appointments\Parties\System;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Appointments\Proposer;
use App\Domain\Appointments\Side;
use App\Domain\Jobs\Job;

/** Systém (časovače, konzumenti): žádná strana, termín nezakládá, pouští lhůty a připomínky a uvolňuje termíny po změně jiného. */
final readonly class SystemParty implements Party
{
    public function name(): string
    {
        return ActorKind::System->value;
    }

    public function side(Actor $actor): ?Side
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

    /** Systém čas nenavrhuje ani nepotvrzuje. */
    public function decidesCollisions(): bool
    {
        return false;
    }

    public function authorize(Actor $actor, Job $job): void {}

    /**
     * Zprávou pro řemeslníka jsou jen události, které větu mají: termín, který zákazník
     * nepotvrdil ani v prodloužené lhůtě nebo do začátku termínu, a podržení, které řemeslník
     * do lhůty nepotvrdil (#231). Přesun se zrušeným původním a prohraná srážka text nemají.
     */
    public function notifiesTradesman(): bool
    {
        return true;
    }
}
