<?php

namespace App\Domain\Assistant\Subjects\Room\MootCards;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Subjects\TopicCards;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\DecisionTopic;

/**
 * Vyřízená karta vzala smysl ostatním kartám téhož rozhodnutí (#1181): řemeslník rozhodl o tématu
 * ({@see DecisionTopic}) a čekající karty téhož tématu u téhož subjektu se
 * stáhnou, ať nezůstane viset otázka „Potvrdíš ho?“ vedle potvrzeného termínu. Karty hledá {@see TopicCards},
 * stejné místo jako pravidlo „jedno rozhodnutí, jedna karta“. Téma určuje model a obsah karty, kód jen hlídá
 * jedinečnost; text neporovnává (ADR 0041).
 *
 * Rozhodnutí se počítá jen u karty, kterou řemeslník vyřídil (schválená, zamítnutá, zodpovězená). Stažená karta
 * ani karta, jejíž příkaz selhal, téma nevyřešily. Karta s vlastním příkazem a termínem (žádost o termín, srážka)
 * se nestahuje: její termín má vlastní stav a vyřídí se příkazem, ne stažením. Stažení nevyvolává další stažení,
 * protože stažená karta téma nevyřeší.
 *
 * Konzument logu: stažení má klíč události a karty, opakování nic nezdvojí. Okraj: klíč je zatím místnost
 * (subjekt karty), ne zakázka, TODO(#1200).
 */
final readonly class WithdrawMootCards implements Consumer
{
    /** Výsledky, kterými řemeslník o tématu rozhodl. */
    private const array DECIDED = [SettlementOutcome::Approved, SettlementOutcome::Declined, SettlementOutcome::Answered];

    public function __construct(
        private TopicCards $cards,
        private ProposalTypes $types,
        private Actions $actions,
    ) {}

    public function name(): string
    {
        return 'assistant.withdraw_moot_cards';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        /** @var array{outcome?: string} $payload */
        $payload = $event->payload;
        if (! $event->is(ProposalSettled::class) || ! in_array(SettlementOutcome::tryFrom($payload['outcome'] ?? ''), self::DECIDED, true)) {
            return;
        }
        $settled = Proposal::query()->find($event->aggregateId);
        $topic = $settled === null ? null : $this->cards->topicOf($settled);
        if ($settled === null || $topic === null) {
            return;
        }
        foreach ($this->cards->pendingOf(new SubjectRef($settled->subject_type, $settled->subject_id), $topic) as $card) {
            if ($card->id !== $settled->id && ! $this->hasOwnCommand($card)) {
                $this->actions->run(Actor::assistant($event->companyId), new WithdrawProposal($card->id), "proposal.settled:{$event->id}:moot:{$card->id}");
            }
        }
    }

    /** Odkazuje karta na termín (má vlastní příkaz)? Poškozený obsah se bere jako ano: nestahuje se. */
    private function hasOwnCommand(Proposal $card): bool
    {
        try {
            return ($this->types->find($card->type)?->appointmentIds($card) ?? []) !== [];
        } catch (Rejection) {
            return true;
        }
    }
}
