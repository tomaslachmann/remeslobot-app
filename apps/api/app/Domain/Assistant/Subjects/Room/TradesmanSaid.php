<?php

namespace App\Domain\Assistant\Subjects\Room;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnStepKind;
use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Question\QuestionContents;

/**
 * Co řemeslník v rozhovoru odpověděl na předání k této místnosti (#616): jeho vlastní slova, která
 * Bára zapsala ({@see CloseHandoffTool}), zvlášť od toho, co psal zákazník. Tah je dostane jednou a
 * krokem tahu si to zapíše ({@see TurnJournal::recordProposal()}): další tah je už nedostane a obnovený
 * tah je dostane znovu stejně. Předání, které založil tah sám, se nepočítá. Bez porovnávání času:
 * `answered_at` je na sekundy, tah na mikrosekundy. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class TradesmanSaid
{
    public function __construct(
        private TurnJournal $journal,
        private QuestionContents $contents,
    ) {}

    /** @return array{tradesman_said?: list<array{said: string, at: string}>} */
    public function deliver(AssistantTurn $turn, SubjectRef $subject): array
    {
        $said = [];
        $answered = Proposal::query()->where('subject_type', $subject->type)->where('subject_id', $subject->id)
            ->where('status', ProposalStatus::Answered)->orderBy('answered_at')->orderBy('id')->get();

        foreach ($answered as $proposal) {
            $words = $proposal->answer['text'] ?? null;
            if (is_string($words) && $this->contents->tryOf($proposal->payload)?->closesInConversation() === true && ! $this->deliveredElsewhere($proposal, $turn)) {
                $said[] = ['said' => $words, 'at' => $proposal->answered_at?->utc()->format(DATE_ATOM) ?? ''];
                $this->remember($proposal, $turn);
            }
        }

        return $said === [] ? [] : ['tradesman_said' => $said];
    }

    /** Dostal slova už jiný tah než ten, který předání založil, a jiný než tento? */
    private function deliveredElsewhere(Proposal $proposal, AssistantTurn $turn): bool
    {
        return TurnStepRecord::query()->where('kind', TurnStepKind::Proposal)->where('proposal_id', $proposal->id)
            ->whereNotIn('turn_id', array_filter([$turn->id, $proposal->turn_id]))->exists();
    }

    private function remember(Proposal $proposal, AssistantTurn $turn): void
    {
        if (! $this->journal->steps($turn)->hasProposal($proposal->id)) {
            $this->journal->recordProposal($turn, $proposal->id);
        }
    }
}
