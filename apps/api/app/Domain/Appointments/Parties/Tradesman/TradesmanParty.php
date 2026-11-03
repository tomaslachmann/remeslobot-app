<?php

namespace App\Domain\Appointments\Parties\Tradesman;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Appointments\Proposer;
use App\Domain\Appointments\Side;
use App\Domain\Jobs\Job;

/**
 * Řemeslník (uživatel firmy): strana řemeslníka, čas určuje sám, i mimo pracovní dobu a před
 * lhůtou (moje rozhodnutí (implementace)); domluvený termín jiného zákazníka mu odmítne databáze.
 */
final readonly class TradesmanParty implements Party
{
    public function name(): string
    {
        return ActorKind::Tradesman->value;
    }

    public function side(Actor $actor): Side
    {
        return Side::Tradesman;
    }

    public function proposer(): Proposer
    {
        return Proposer::Tradesman;
    }

    public function offersFromCalendar(): bool
    {
        return false;
    }

    public function decidesCollisions(): bool
    {
        return true;
    }

    public function authorize(Actor $actor, Job $job): void {}

    public function notifiesTradesman(): bool
    {
        return false;
    }
}
