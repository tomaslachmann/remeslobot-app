<?php

namespace App\Domain\Assistant\Subjects\Room\MootCards;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Subjects\TopicCards;
use App\Domain\Events\Consumer;
use App\Domain\Events\EventLog;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Events\ProposalAnswered;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Events\ProposalWithdrawn;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Vyřízená karta vzala smysl ostatním kartám téhož rozhodnutí (#1181): řemeslník rozhodl o tématu
 * ({@see DecisionTopic}) a čekající karty téhož tématu u téhož subjektu se
 * stáhnou, ať nezůstane viset otázka „Potvrdíš ho?“ vedle potvrzeného termínu. Karty hledá {@see TopicCards},
 * stejné místo jako pravidlo „jedno rozhodnutí, jedna karta“. Téma určuje model a obsah karty, kód jen hlídá
 * jedinečnost; text neporovnává (ADR 0041).
 *
 * Počítá se karta, kterou řemeslník vyřídil (schválená, zamítnutá, zodpovězená), i stažená (podržení termínu
 * vypršelo a karta termínu se stáhla, otázky k němu by visely). Nahrazená karta (má nástupce) a karta, jejíž příkaz
 * selhal, téma nevyřešily; karta založená po vyřízení se nestahuje. Karta s vlastním příkazem a termínem (žádost o termín, srážka)
 * se nestahuje: její termín má vlastní stav a vyřídí se příkazem, ne stažením. Stažení stažených karet
 * další stažení nezmění: už stažené karty akce odmítne a nic se nezdvojí.
 *
 * Konzument logu: stažení má klíč události a karty, opakování nic nezdvojí. Okraj: klíč je zatím místnost
 * (subjekt karty), ne zakázka, TODO(#1200).
 */
final readonly class WithdrawMootCards implements Consumer
{
    /** Výsledky, po kterých ostatní karty tématu ztratily smysl: rozhodnutí řemeslníka, nebo stažení karty (vypršelé podržení termínu). */
    private const array DECIDED = [SettlementOutcome::Approved, SettlementOutcome::Declined, SettlementOutcome::Answered, SettlementOutcome::Withdrawn];

    public function __construct(
        private TopicCards $cards,
        private ProposalTypes $types,
        private Actions $actions,
        private EventLog $log,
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
        // Nahrazená karta čeká dál ve svém nástupci: ten se nestahuje (nahrazení zakládá Bára sama). Kartu, kterou
        // stáhl tento konzument, neřeší: stahoval by karty založené až po původním vyřízení.
        if ($settled === null || $topic === null || Proposal::query()->where('supersedes_id', $settled->id)->exists() || $this->withdrawnHere($settled)) {
            return;
        }
        $decidedAt = $this->decidedAt($event, $settled);
        foreach ($this->cards->pendingOf(new SubjectRef($settled->subject_type, $settled->subject_id), $topic) as $card) {
            // Karta založená po vyřízení (Bára stáhla otázku a položila novou) smysl neztratila.
            if ($card->id !== $settled->id && $card->created_at <= $decidedAt && ! $this->hasOwnCommand($card)) {
                $this->actions->run(Actor::assistant($event->companyId), new WithdrawProposal($card->id), "proposal.settled:{$event->id}:moot:{$card->id}");
            }
        }
    }

    /**
     * Kdy se karta vyřídila: čas stažení nebo odpovědi, ne čas události `proposal.settled`, kterou exekutor zapíše
     * později. Kartu, kterou Bára založila mezitím, vyřízení smyslu nezbavilo.
     */
    private function decidedAt(StoredEvent $event, Proposal $settled): CarbonImmutable
    {
        $decided = $this->log->latest(ProposalWithdrawn::class, $settled->id) ?? $this->log->latest(ProposalAnswered::class, $settled->id);

        return ($decided ?? $event)->occurredAt;
    }

    /** Stáhl kartu tento konzument (klíč stažení nese ID karty)? */
    private function withdrawnHere(Proposal $card): bool
    {
        return DB::table('action_invocations')->where('idempotency_key', 'like', "proposal.settled:%:moot:{$card->id}")->exists();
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
