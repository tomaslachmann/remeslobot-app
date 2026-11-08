<?php

namespace App\Domain\Assistant\Subjects\Room\FollowUp;

use App\Domain\Actions\ActorKind;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\Room\RoomTurnTrigger;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalAnswered;
use App\Domain\Proposals\Proposal;

/**
 * Bára zavřela předání podle odpovědi řemeslníka v rozhovoru (#731): zákazník dostane navazující tah.
 * Odpověď řemeslníka na kartě nese aktéra `tradesman`, tudy nejde a žádný tah nespustí (#616, #731): aktér
 * je z události, kterou zapsala akce, ne z tvrzení klienta, a odpovědět jako parťák umí jen `AnswerInConversation`.
 *
 * Job jde do fronty v transakci konzumenta spolu s kurzorem, stejně jako {@see RoomTurnTrigger}:
 * po pádu se nic nezopakuje ani neztratí. Když zákazníkovi psát nejde, tah nevznikne; řemeslníkovi to Bára
 * řekla výsledkem nástroje ({@see CustomerFollowUp::obstacle()}).
 */
final readonly class FollowUpTrigger implements Consumer
{
    public function __construct(private CustomerFollowUp $followUps) {}

    public function name(): string
    {
        return 'assistant.customer_follow_ups';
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
        $room = $this->followUps->room($proposal);

        if ($room !== null && $this->followUps->obstacle($proposal, AssistantMode::Customer) === null) {
            dispatch(new RunAssistantTurn($event->companyId, RoomTurnSubject::NAME, $room, AssistantMode::Customer, followUpOf: $proposal->id));
        }
    }
}
