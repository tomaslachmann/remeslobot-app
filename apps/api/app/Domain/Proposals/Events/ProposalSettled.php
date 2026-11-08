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

/**
 * Exekutor návrh po rozhodnutí vyřídil: událost v místnosti nebo rozhovoru subjektu, na kterou navazuje další tah parťáka (návrh §2.4).
 *
 * Nad návrhem, který nevyšel (zamítnutý, stažený, neprovedený), se parťák zamyslí (#522); schválený
 * a zodpovězený návrh podnět nezaloží. Nad kým, řekne modul subjektu návrhu
 * ({@see ProposalSubject::cueSubject()}): podnět má jen návrh v místnosti, což je moje rozhodnutí
 * (implementace).
 */
final class ProposalSettled implements Cueing
{
    /** Výsledky, nad kterými se parťák zamyslí. */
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
        if (! in_array(SettlementOutcome::from($payload['outcome']), self::CUES, true)) {
            return null;
        }
        $proposal = Proposal::query()->find($event->aggregateId);

        return $proposal === null ? null : app(ProposalSubjects::class)->find($proposal->subject_type)?->cueSubject($proposal->subject_id);
    }
}
