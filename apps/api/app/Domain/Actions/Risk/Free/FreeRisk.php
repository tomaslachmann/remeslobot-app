<?php

namespace App\Domain\Actions\Risk\Free;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\RiskClass;
use App\Domain\Actions\Risk\RiskDecision;
use Closure;

/** Volná akce (čtení, poznámka): provede se vždy, bez návrhu a bez zprávy řemeslníkovi. */
final readonly class FreeRisk implements RiskClass
{
    public function name(): string
    {
        return 'free';
    }

    public function markers(): array
    {
        return [Free::class];
    }

    public function decide(Actor $actor, Closure $granted): RiskDecision
    {
        return RiskDecision::execute($this->name());
    }
}
