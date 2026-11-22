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
        return $this->people([$proposalId])[strtolower($proposalId)] ?? null;
    }

    /**
     * Kdo stáhl návrhy `$proposalIds` ({@see self::person()}), jedním dotazem do logu.
     *
     * @param  list<string>  $proposalIds
     * @return array<string, string> ID člověka podle ID návrhu; bez člověka návrh chybí
     */
    public function people(array $proposalIds): array
    {
        $people = [];
        foreach ($this->log->latestOf(ProposalWithdrawn::class, $proposalIds) as $proposalId => $withdrawn) {
            if (in_array(ActorKind::tryFrom($withdrawn->actorKind), self::PEOPLE, true) && $withdrawn->actorId !== null) {
                $people[(string) $proposalId] = $withdrawn->actorId;
            }
        }

        return $people;
    }
}
