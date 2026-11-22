<?php

namespace App\Domain\Appointments\Parties\Customer;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Appointments\Proposer;
use App\Domain\Appointments\Side;
use App\Domain\Jobs\Job;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zákazník přes odkaz: strana zákazníka, jen termíny vlastní zakázky. Zrušit i přesunout smí
 * kdykoli (rozhodnutí zakladatele 4); o každé změně řemeslníkovi řekne myšlení (#231).
 */
final readonly class CustomerLinkParty implements Party
{
    public function name(): string
    {
        return ActorKind::CustomerLink->value;
    }

    public function side(Actor $actor): Side
    {
        return Side::Customer;
    }

    public function proposer(): Proposer
    {
        return Proposer::Customer;
    }

    public function offersFromCalendar(): bool
    {
        return true;
    }

    public function decidesCollisions(): bool
    {
        return true;
    }

    public function authorize(Actor $actor, Job $job): void
    {
        if ($actor->id === null || strtolower($job->customer_person_id) !== strtolower($actor->id)) {
            throw (new ModelNotFoundException)->setModel(Job::class, [$job->id]);
        }
    }

    public function notifiesTradesman(): bool
    {
        return true;
    }
}
