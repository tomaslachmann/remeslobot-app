<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\FollowUps\FollowUps;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Registr druhů návrhů (pod {@see ProposalsServiceProvider::TYPES}).
 *
 * @extends NamedRegistry<ProposalType>
 */
final class ProposalTypes extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Druh návrhu';
    }

    protected function type(): string
    {
        return ProposalType::class;
    }

    /** Každý navazující krok, který druhy uvádějí, je registrovaný. */
    public function assertFollowUps(FollowUps $followUps): void
    {
        foreach ($this->all() as $type) {
            if ($type->followUp() !== null && $followUps->find($type->followUp()) === null) {
                throw new LogicException("Druh návrhu {$type->name()} uvádí neregistrovaný navazující krok {$type->followUp()}.");
            }
        }
    }
}
