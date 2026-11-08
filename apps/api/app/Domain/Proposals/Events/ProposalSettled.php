<?php

namespace App\Domain\Proposals\Events;

use App\Domain\Actions\ActorKind;
use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventLog;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\ProposalSubject;
use App\Domain\Proposals\Subjects\ProposalSubjects;

/**
 * Exekutor návrh po rozhodnutí vyřídil: událost v místnosti nebo rozhovoru subjektu, na kterou navazuje další tah parťáka (návrh §2.4).
 *
 * Nad návrhem, který nevyšel (zamítnutý, stažený, neprovedený), se parťák zamyslí (#522); schválený
 * a zodpovězený návrh podnět nezaloží. Stažený jen tehdy, když ho stáhl člověk (zakladatel
 * 8. 11. 2026 v PR #675): když parťák sám stáhne nebo nahradí svou otázku (`SupersedeProposal`,
 * `StaleQuestions` u termínů), podnět by ho budil vlastní technickou výměnou. Kdo stáhl, říká
 * aktér události `proposal.withdrawn`, vyřízení zapisuje exekutor za systém. Nad kým, řekne
 * modul subjektu návrhu ({@see ProposalSubject::cueSubject()}): podnět má jen návrh v místnosti,
 * což je moje rozhodnutí (implementace).
 */
final class ProposalSettled implements Cueing
{
    /** Výsledky, nad kterými se parťák zamyslí. */
    private const array CUES = [SettlementOutcome::Declined, SettlementOutcome::Withdrawn, SettlementOutcome::Failed];

    /** Aktéři, kteří jsou člověk: jen jejich stažení je podnět. */
    private const array PEOPLE = [ActorKind::Tradesman, ActorKind::User, ActorKind::CustomerLink];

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
        if (! in_array($outcome, self::CUES, true) || ($outcome === SettlementOutcome::Withdrawn && ! $this->withdrawnByPerson($event->aggregateId))) {
            return null;
        }
        $proposal = Proposal::query()->find($event->aggregateId);

        return $proposal === null ? null : app(ProposalSubjects::class)->find($proposal->subject_type)?->cueSubject($proposal->subject_id);
    }

    /** Log se řeší až tady: typy událostí se sestavují s ním. */
    private function withdrawnByPerson(string $proposalId): bool
    {
        $withdrawn = app(EventLog::class)->latest(ProposalWithdrawn::class, $proposalId);

        return $withdrawn !== null && in_array(ActorKind::tryFrom($withdrawn->actorKind), self::PEOPLE, true);
    }
}
