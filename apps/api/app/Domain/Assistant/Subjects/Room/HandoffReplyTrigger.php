<?php

namespace App\Domain\Assistant\Subjects\Room;

use App\Domain\Actions\ActorKind;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalAnswered;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\Question\QuestionContents;
use Illuminate\Support\Facades\Log;

/**
 * Bára zavřela předání podle odpovědi řemeslníka v rozhovoru (#616; zakladatel 8. 11. 2026: „Bára mu
 * odpoví (Recommended)“): zákazník dostane nový tah. Konzument logu vrátí kurzor před poslední vstupy,
 * ať je tah pro zákazníka má a Bára mu odpoví, co řemeslník řekl ({@see TradesmanSaid}); job jde do
 * fronty v transakci konzumenta spolu s kurzorem, stejně jako {@see RoomTurnTrigger}, takže po pádu se
 * nic nezopakuje ani neztratí a druhý tah nevznikne. Odpověď ťuknutím nebo přes API tudy nejde,
 * ta se nemění (#616). Předání v rozhovoru řemeslníka (bez místnosti) žádného zákazníka nemá.
 *
 * TODO(#58): cena a termín, které řemeslník řekl, zatím k zákazníkovi přes kartu nedojdou; tah s nimi
 * skončí kontrolou odpovědi a dalším předáním. Až bude `tradesman_said` (viz `TradesmanMode`, #214).
 */
final readonly class HandoffReplyTrigger implements Consumer
{
    public function __construct(
        private TurnJournal $journal,
        private ProposalSubjects $subjects,
        private QuestionContents $contents,
    ) {}

    public function name(): string
    {
        return 'assistant.handoff_replies';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(ProposalAnswered::class) || $event->actorKind !== ActorKind::Assistant->value) {
            return;
        }
        $proposal = Proposal::query()->findOrFail($event->aggregateId);

        if ($this->contents->tryOf($proposal->payload)?->closesInConversation() !== true) {
            return;
        }
        $room = $this->subjects->find($proposal->subject_type)?->cueSubject($proposal->subject_id);

        if ($room === null) {
            return;
        }
        $this->journal->reopenLatest($event->companyId, AssistantMode::Customer, RoomTurnSubject::NAME, $room->id, $proposal->id, $proposal->turn_id);
        dispatch(new RunAssistantTurn($event->companyId, RoomTurnSubject::NAME, $room->id, AssistantMode::Customer));
        Log::info('Bára se vrací k zákazníkovi po odpovědi řemeslníka.', ['proposal_id' => $proposal->id, 'room_id' => $room->id]);
    }
}
