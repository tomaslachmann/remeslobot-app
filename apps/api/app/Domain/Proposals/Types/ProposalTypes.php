<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\FollowUps\FollowUps;
use App\Domain\Proposals\Proposal;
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

    /**
     * Druh návrhu `$proposal` uvnitř jeho typu (u schválení odložený příkaz, {@see KindedType}); `null`, když typ
     * druhy nemá, registr ho nezná, nebo obsah dnešní tvar nepřečte.
     */
    public function kindOf(Proposal $proposal): ?string
    {
        $type = $this->find($proposal->type);

        return $type instanceof KindedType ? $type->kind($proposal) : null;
    }

    /** Český popis druhu návrhu `$proposal` pro řemeslníka ({@see KindedType::kindLabel()}); `null` jako u {@see self::kindOf()}. */
    public function kindLabelOf(Proposal $proposal): ?string
    {
        $type = $this->find($proposal->type);

        return $type instanceof KindedType ? $type->kindLabel($proposal) : null;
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
