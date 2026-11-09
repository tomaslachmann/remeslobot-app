<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\ActorKind;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Events\ProposalWithdrawn;

/**
 * Kdo návrh stáhl, podle aktéra události `proposal.withdrawn`; vyřízení zapisuje exekutor za systém,
 * takže to z výsledku poznat nejde. Čte log ve firmě z kontextu.
 */
final readonly class WithdrawnBy
{
    /** Aktéři, kteří jsou člověk. */
    private const array PEOPLE = [ActorKind::Tradesman, ActorKind::User, ActorKind::CustomerLink];

    public function __construct(private EventLog $log) {}

    /** ID člověka, který návrh stáhl; `null`, když ho stáhl parťák nebo systém, nebo stažený není. */
    public function person(string $proposalId): ?string
    {
        $withdrawn = $this->log->latest(ProposalWithdrawn::class, $proposalId);

        return $withdrawn !== null && in_array(ActorKind::tryFrom($withdrawn->actorKind), self::PEOPLE, true) ? $withdrawn->actorId : null;
    }
}
