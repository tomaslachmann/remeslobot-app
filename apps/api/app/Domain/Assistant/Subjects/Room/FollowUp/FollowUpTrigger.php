<?php

namespace App\Domain\Assistant\Subjects\Room\FollowUp;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\FollowUp\UnrelayedAnswer;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\Room\RoomTurnTrigger;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\AnswerRelayRequested;
use App\Domain\Proposals\Events\ProposalAnswered;
use App\Domain\Proposals\Proposal;

/**
 * Zákazník dostane navazující tah, když má Bára předat, co řemeslník řekl: buď předání zavřela podle jeho
 * odpovědi v rozhovoru (#731, událost `AnswerRelayRequested` znamená slib), nebo řemeslník odpověděl na kartu,
 * kterou položila kvůli zákazníkovi, rychlým tlačítkem (#810) nebo vlastními slovy (#827)
 * ({@see CustomerFollowUp::relaysAnswer()}). Zavření s „nic mu nepiš“ žádný tah nespustí (#616, #731;
 * zakladatel 8. 11. 2026: „Respektovat (Recommended)“).
 *
 * Job jde do fronty v transakci konzumenta spolu s kurzorem, stejně jako {@see RoomTurnTrigger}:
 * po pádu se nic nezopakuje ani neztratí. Když zákazníkovi psát nešlo už při zavření, událost nevznikla a
 * řemeslníkovi to Bára řekla výsledkem nástroje ({@see CustomerFollowUp::obstacle()}). Odpověď na kartě žádný
 * tah Báry nemá, takže překážku řemeslníkovi řekne zpráva ({@see UnrelayedAnswer}).
 */
final readonly class FollowUpTrigger implements Consumer
{
    public function __construct(private CustomerFollowUp $followUps, private UnrelayedAnswer $unrelayed) {}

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
        if ($event->is(AnswerRelayRequested::class)) {
            $proposal = Proposal::query()->findOrFail($event->aggregateId);
            $room = $this->followUps->room($proposal);

            // Překážku, která vznikla po slibu, řeší job: tah skončí zálohou a řemeslník dostane předání.
            if ($room !== null) {
                $this->followUp($event, $room, $proposal);
            }
        } elseif ($event->is(ProposalAnswered::class)) {
            $this->answered($event);
        }
    }

    /** Odpověď na kartě: tah vznikne jen u odpovědi, kterou karta předává, na otázku kvůli zákazníkovi. */
    private function answered(StoredEvent $event): void
    {
        $proposal = Proposal::query()->find($event->aggregateId);
        $room = $proposal !== null && $this->followUps->relaysAnswer($proposal) ? $this->followUps->room($proposal) : null;

        if ($proposal === null || $room === null) {
            return;
        }
        $obstacle = $this->followUps->obstacle($proposal, AssistantMode::Customer);

        if ($obstacle === null) {
            $this->followUp($event, $room, $proposal);
        } else {
            $this->unrelayed->tell($event->companyId, $proposal, $room, $obstacle);
        }
    }

    private function followUp(StoredEvent $event, string $room, Proposal $proposal): void
    {
        dispatch(new RunFollowUpTurn($event->companyId, RoomTurnSubject::NAME, $room, AssistantMode::Customer, $proposal->id));
    }
}
