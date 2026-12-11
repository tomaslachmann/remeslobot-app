<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues;

use App\Domain\Assistant\Modes\Watcher\Answers\AnsweringMember;
use App\Domain\Assistant\Sources\Cue\CueSource;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;

/**
 * Karty, jejichž odpověď probudila myslící tah: podnět, který tah vzal (`assistant_cues.turn_id`), vznikl z vyřízení
 * karty odpovědí (`proposal.settled` s výsledkem `answered`, #1178). Jen výsledek `answered`: příkaz, který po odpovědi
 * neprošel (`failed`), systém právě odmítl provést. Podněty slité do porady se nepočítají, `turn_id` tahu nemají.
 * Sdílí je podklad slov řemeslníka ({@see CueSource::checkFacts()}) a jednání za člena, který odpověděl
 * ({@see AnsweringMember}, #1927).
 */
final readonly class AnsweredCards
{
    public function __construct(private EventLog $events) {}

    /**
     * Karty v pořadí podnětů tahu (`due_at`, `id`).
     *
     * @return list<Proposal>
     */
    public function of(string $turnId): array
    {
        $cards = [];
        foreach (AssistantCue::query()->where('turn_id', $turnId)->orderBy('due_at')->orderBy('id')->get() as $cue) {
            $event = $this->events->findById($cue->source_ref);
            $answered = $event !== null && $event->is(ProposalSettled::class) && ($event->payload['outcome'] ?? null) === SettlementOutcome::Answered->value;
            $card = $answered ? Proposal::query()->find($event->aggregateId) : null;
            if ($card !== null) {
                $cards[] = $card;
            }
        }

        return $cards;
    }
}
