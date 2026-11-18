<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\ProposalSubject;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\WithdrawnBy;

/**
 * Exekutor návrh po rozhodnutí vyřídil: událost v místnosti nebo rozhovoru subjektu, na kterou navazuje další tah parťáka (návrh §2.4).
 *
 * Nad návrhem, který nevyšel (zamítnutý, stažený, neprovedený), se parťák zamyslí (#522); schválený
 * a zodpovězený návrh podnět nezaloží. Stažený jen tehdy, když ho stáhl člověk (zakladatel
 * 8. 11. 2026 v PR #675): když parťák sám stáhne nebo nahradí svou otázku (`SupersedeProposal`,
 * `StaleQuestions` u termínů), podnět by ho budil vlastní technickou výměnou. Kdo stáhl, říká
 * aktér události `proposal.withdrawn` ({@see WithdrawnBy}; řeší se až při čtení, typy událostí se
 * s logem sestavují). Nad kým, řekne
 * modul subjektu návrhu ({@see ProposalSubject::cueSubject()}): místnost, zakázka (#1158).
 *
 * Jedna karta, jedna reakce (rozhodnutí orchestrátora k review #1177 S1, zapsané v #1158): když výsledek
 * karty spustí tah v rozhovoru řemeslníka (karta z jeho rozhovoru, #761, nebo neprovedená karta, jejíž
 * výsledek jde tomu, kdo ji vyřídil, #823), zareaguje Bára tam a podnět nevznikne. Pozná to port
 * {@see TurnOrigins}, ne režim tahu.
 */
final class ProposalSettled implements Cueing
{
    /** Výsledky, nad kterými se parťák zamyslí; podnět dává subjekt karty. */
    private const array CUES = [SettlementOutcome::Declined, SettlementOutcome::Withdrawn, SettlementOutcome::Failed];

    public function name(): string
    {
        return 'proposal.settled';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'proposal';
    }

    public function payload(): array
    {
        return [
            'subject_id' => Field::id(),
            'outcome' => Field::oneOf(...SettlementOutcome::cases()),
            'step_id' => Field::id()->nullable(),
        ];
    }

    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        /** @var array{outcome: string} $payload schéma typu události */
        $payload = $event->payload;
        $outcome = SettlementOutcome::from($payload['outcome']);
        if (! in_array($outcome, self::CUES, true) || ($outcome === SettlementOutcome::Withdrawn && app(WithdrawnBy::class)->person($event->aggregateId) === null)) {
            return null;
        }
        $proposal = Proposal::query()->find($event->aggregateId);

        return $proposal === null || self::followedUpInConversation($proposal, $outcome)
            ? null
            : app(ProposalSubjects::class)->find($proposal->subject_type)?->cueSubject($proposal->subject_id);
    }

    /** Spustí výsledek karty tah v rozhovoru řemeslníka (stejné podmínky jako zápis do rozhovoru, #761, #823)? */
    private static function followedUpInConversation(Proposal $proposal, SettlementOutcome $outcome): bool
    {
        if ($proposal->turn_id === null) {
            return false;
        }
        $origins = app(TurnOrigins::class);

        return $origins->conversationOwner($proposal->turn_id) !== null
            || ($outcome === SettlementOutcome::Failed && $origins->outcomeGoesToDecider($proposal->turn_id));
    }
}
