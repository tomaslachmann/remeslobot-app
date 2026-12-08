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
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Events\AnswerRelayRequested;
use App\Domain\Proposals\Events\ProposalAnswered;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\SettlementOutcome;

/**
 * Zákazník dostane navazující tah, když má Bára předat, co řemeslník řekl: buď předání zavřela podle jeho
 * odpovědi v rozhovoru (#731, událost `AnswerRelayRequested` znamená slib), nebo řemeslník odpověděl na kartu,
 * kterou položila kvůli zákazníkovi, rychlým tlačítkem (#810) nebo vlastními slovy (#827), u karty s příkazem
 * až po jeho provedení (potvrzený jiný čas podržení, #1073)
 * ({@see RelayedAnswers::toCustomer()}). Zavření s „nic mu nepiš“ žádný tah nespustí (#616, #731;
 * zakladatel 8. 11. 2026: „Respektovat (Recommended)“).
 *
 * Job jde do fronty v transakci konzumenta spolu s kurzorem, stejně jako {@see RoomTurnTrigger}:
 * po pádu se nic nezopakuje ani neztratí. Když zákazníkovi psát nešlo už při zavření, událost nevznikla a
 * řemeslníkovi to Bára řekla výsledkem nástroje ({@see CustomerFollowUp::obstacle()}). Odpověď na kartě žádný
 * tah Báry nemá, takže překážku řemeslníkovi řekne zpráva ({@see UnrelayedAnswer}).
 */
final readonly class FollowUpTrigger implements Consumer
{
    public function __construct(private CustomerFollowUp $followUps, private UnrelayedAnswer $unrelayed, private RelayedAnswers $relayed) {}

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
            $this->answered($event, settled: false);
        } elseif ($event->is(ProposalSettled::class)) {
            $this->answered($event, settled: true);
        }
    }

    /**
     * Odpověď na kartě: tah vznikne jen u odpovědi, kterou karta předává, na otázku kvůli zákazníkovi. Karta bez
     * příkazu hned po odpovědi (`$settled` false), karta s příkazem až po vyřízení, a jen když příkaz prošel
     * (#1073). Neprovedenou kartu řeší podnět z `proposal.settled`, nebo tah v rozhovoru řemeslníka, když na výsledek
     * čeká tah, který na kartu odpověděl větou ({@see CardConversation::outcomeStartsTurn()}, #1821);
     * pak se podnět nevzbudí.
     */
    private function answered(StoredEvent $event, bool $settled): void
    {
        $proposal = Proposal::query()->find($event->aggregateId);
        if ($proposal === null || ! $this->relayedNow($proposal, $settled)) {
            return;
        }
        $room = $this->followUps->room($proposal);

        if ($room === null) {
            return;
        }
        $obstacle = $this->followUps->obstacle($proposal, AssistantMode::Customer);

        if ($obstacle === null) {
            $this->followUp($event, $room, $proposal);
        } else {
            $this->unrelayed->tell($event->companyId, $proposal, $room, $obstacle);
        }
    }

    /** Předává karta odpověď a je na to teď ta správná chvíle (po odpovědi, nebo po provedení příkazu)? */
    private function relayedNow(Proposal $proposal, bool $settled): bool
    {
        return $this->relayed->toCustomer($proposal) && $this->followUps->waitsForCommand($proposal) === $settled
            && (! $settled || $proposal->outcome === SettlementOutcome::Answered);
    }

    private function followUp(StoredEvent $event, string $room, Proposal $proposal): void
    {
        dispatch(new RunFollowUpTurn($event->companyId, RoomTurnSubject::NAME, $room, AssistantMode::Customer, $proposal->id));
    }
}
