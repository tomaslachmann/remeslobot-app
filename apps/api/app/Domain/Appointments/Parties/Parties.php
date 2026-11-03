<?php

namespace App\Domain\Appointments\Parties;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Appointments\AppointmentsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr aktérů termínu podle `ActorKind` (pod {@see AppointmentsServiceProvider::PARTIES}).
 * Kdo jedná za uživatele firmy (řemeslník, parťák za něj, `Actor::actsForUser()`), jedná za
 * stranu řemeslníka (#212).
 *
 * @extends NamedRegistry<Party>
 */
final class Parties extends NamedRegistry
{
    public function of(Actor $actor): Party
    {
        return $this->get($actor->actsForUser() ? ActorKind::Tradesman->value : $actor->kind->value);
    }

    public function named(string $actorKind): ?Party
    {
        return $this->find($actorKind);
    }

    protected function kind(): string
    {
        return 'Aktér termínu';
    }

    protected function type(): string
    {
        return Party::class;
    }
}
