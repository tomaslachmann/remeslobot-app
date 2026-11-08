<?php

namespace App\Domain\Assistant\Subjects\Room\FollowUp;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\Room\RoomTurnTrigger;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\AnswerRelayRequested;
use App\Domain\Proposals\Proposal;

/**
 * Bára zavřela předání podle odpovědi řemeslníka v rozhovoru a má ji předat (#731): zákazník dostane
 * navazující tah. Událost zapisuje jen `AnswerInConversation`, takže odpověď na kartě ani zavření
 * s „nic mu nepiš“ žádný tah nespustí (#616, #731; zakladatel 8. 11. 2026: „Respektovat (Recommended)“).
 *
 * Job jde do fronty v transakci konzumenta spolu s kurzorem, stejně jako {@see RoomTurnTrigger}:
 * po pádu se nic nezopakuje ani neztratí. Když zákazníkovi psát nešlo už při zavření, událost nevznikla a
 * řemeslníkovi to Bára řekla výsledkem nástroje ({@see CustomerFollowUp::obstacle()}); událost tedy znamená slib.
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
        if (! $event->is(AnswerRelayRequested::class)) {
            return;
        }
        $proposal = Proposal::query()->findOrFail($event->aggregateId);
        $room = $this->followUps->room($proposal);

        // Překážku, která vznikla po slibu, řeší job: tah skončí zálohou a řemeslník dostane předání.
        if ($room !== null) {
            dispatch(new RunFollowUpTurn($event->companyId, RoomTurnSubject::NAME, $room, AssistantMode::Customer, $proposal->id));
        }
    }
}
