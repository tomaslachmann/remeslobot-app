<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\InvocationKeys;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Execution\CommandKey;
use App\Domain\Proposals\Types\Answer;
use Carbon\CarbonImmutable;

/**
 * Způsobil událost řemeslník tím, že rozhodl kartu (#2480)? Vyřízení i příkaz karty zapisuje exekutor, z aktéra události
 * to poznat nejde. Kartu řekne vyřízení ({@see ProposalSettled}), nebo klíč příkazu, který ji provedl ({@see CommandKey}).
 * Kdo ji rozhodl, řekne karta sama. Čte ve firmě z kontextu.
 */
final readonly class TradesmanDecisions
{
    public function __construct(private WithdrawnBy $withdrawnBy) {}

    /**
     * Kdy řemeslník rozhodl kartu, ze které událost vznikla. `null`, když událost z karty není, nebo ji nerozhodl on:
     * odpověděla za něj dohoda ({@see Answer::byAgreement()}), nebo ji stáhl parťák, systém či zákazník.
     */
    public function behind(StoredEvent $event): ?CarbonImmutable
    {
        $card = self::card($event);

        return match (true) {
            $card === null => null,
            $card->answered_by !== null => Answer::byAgreement($card->answer ?? []) ? null : self::decidedAt($card, $card->answered_at),
            $this->withdrawnBy->people([$card->id], WithdrawnBy::MEMBERS) !== [] => self::decidedAt($card, $card->withdrawn_at),
            default => null,
        };
    }

    /**
     * Tah, který založil kartu, ze které událost vznikla a kterou za řemeslníka schválila dohoda. `null`, když událost
     * z karty není, nerozhodla ji dohoda, nebo ji nezaložil tah.
     */
    public function agreedInTurn(StoredEvent $event): ?string
    {
        $card = self::card($event);

        return $card !== null && Answer::byAgreement($card->answer ?? []) ? $card->turn_id : null;
    }

    /** Karta, ze které událost vznikla: vyřízená karta, nebo karta z klíče příkazu. */
    private static function card(StoredEvent $event): ?Proposal
    {
        $cardId = $event->is(ProposalSettled::class) ? $event->aggregateId : CommandKey::cardId(InvocationKeys::of($event->causationId) ?? '');

        return $cardId === null ? null : Proposal::query()->find($cardId);
    }

    /** Rozhodnutí je na hodinách databáze, vyřízení na hodinách aplikace: platí dřívější, ať lhůta od činu nikdy nekončí po lhůtě od vyřízení. */
    private static function decidedAt(Proposal $card, ?CarbonImmutable $at): ?CarbonImmutable
    {
        return $at === null || $card->settled_at === null ? $at : min($at, $card->settled_at);
    }
}
