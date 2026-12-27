<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\InvocationKeys;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Execution\CommandKey;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Steps\Steps;
use Carbon\CarbonImmutable;

/**
 * Způsobil událost řemeslník tím, že sám rozhodl kartu (#2480)? Vyřízení i příkaz karty zapisuje exekutor, z aktéra události
 * to poznat nejde. Kartu řekne {@see self::card()}, kdo a kdy ji rozhodl, řekne karta sama. Čte ve firmě z kontextu.
 */
final readonly class TradesmanDecisions
{
    public function __construct(private WithdrawnBy $withdrawnBy, private Steps $steps) {}

    /**
     * Kdy řemeslník rozhodl kartu, ze které událost vznikla. `null`, když událost z karty není, nebo ji nerozhodl on sám:
     * stáhl ji parťák, systém či zákazník, nebo ji za něj vyřídila Bára, podle dohody ({@see Answer::byAgreement()}) nebo
     * podle jeho věty v rozhovoru ({@see Answer::entryOf()}). Kdy to řekl, ví pak jen rozhovor, ne karta.
     */
    public function behind(StoredEvent $event): ?CarbonImmutable
    {
        $card = $this->card($event);
        $answer = $card->answer ?? [];

        return match (true) {
            $card === null, Answer::byAgreement($answer), Answer::entryOf($answer) !== null => null,
            $card->answered_by !== null => self::decidedAt($card, $card->answered_at),
            $this->withdrawnBy->people([$card->id], WithdrawnBy::MEMBERS) !== [] => self::decidedAt($card, $card->withdrawn_at),
            default => null,
        };
    }

    /**
     * Karta, ze které událost vznikla: vyřízená karta ({@see ProposalSettled}), karta z klíče příkazu ({@see CommandKey}), nebo
     * karta, jejíž krok v deníku nese záznam příkazu. Zápis platby má klíč ze zprávy, ne z karty, takže ho pozná jen deník.
     */
    public function card(StoredEvent $event): ?Proposal
    {
        $cardId = $event->is(ProposalSettled::class)
            ? $event->aggregateId
            : CommandKey::cardId(InvocationKeys::of($event->causationId) ?? '') ?? $this->steps->proposalBehind($event->causationId);

        return $cardId === null ? null : Proposal::query()->find($cardId);
    }

    /** Rozhodnutí je na hodinách databáze, vyřízení na hodinách aplikace: platí dřívější, ať lhůta od činu nikdy nekončí po lhůtě od vyřízení. */
    private static function decidedAt(Proposal $card, ?CarbonImmutable $at): ?CarbonImmutable
    {
        return $at === null || $card->settled_at === null ? $at : min($at, $card->settled_at);
    }
}
