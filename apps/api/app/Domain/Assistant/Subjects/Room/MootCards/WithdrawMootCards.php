<?php

namespace App\Domain\Assistant\Subjects\Room\MootCards;

use App\Domain\Assistant\Subjects\TopicCards;
use App\Domain\Events\Consumer;
use App\Domain\Events\EventLog;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalAnswered;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Events\ProposalWithdrawn;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Question\DecisionTopic;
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
        private MootCards $moot,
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
        // Jen karty založené po založení vyřízené karty a před jejím vyřízením: reakce na ni (otázka Hlídače k termínové kartě).
        // Starší otázka může patřit k jiné zakázce téhož zákazníka a její stažení by znamenalo ztrátu požadavku.
        // Pořadí dává `seq` událostí, sekundový `created_at` by karty ze stejné vteřiny nerozlišil. TODO(#1200): klíč je místnost.
        $decidedSeq = $this->decidedSeq($event, $settled);
        $raised = $this->log->latestOf(ProposalRaised::class, [$settled->id, ...array_map(fn (Proposal $card) => $card->id, $cards = $this->moot->of(new SubjectRef($settled->subject_type, $settled->subject_id), $topic))]);
        $since = ($raised[$settled->id] ?? null)?->seq;
        foreach ($cards as $card) {
            $seq = ($raised[$card->id] ?? null)?->seq;
            if ($card->id !== $settled->id && $since !== null && $seq !== null && $seq > $since && $seq < $decidedSeq) {
                $this->moot->withdraw($event->companyId, $card, "proposal.settled:{$event->id}:moot:{$card->id}");
            }
        }
    }

    /**
     * Pořadí vyřízení karty v logu: stažení nebo odpověď, ne událost `proposal.settled`, kterou exekutor zapíše
     * později. Kartu, kterou Bára založila mezitím, vyřízení smyslu nezbavilo.
     */
    private function decidedSeq(StoredEvent $event, Proposal $settled): int
    {
        $decided = $this->log->latest(ProposalWithdrawn::class, $settled->id) ?? $this->log->latest(ProposalAnswered::class, $settled->id);

        return ($decided ?? $event)->seq;
    }

    /** Stáhl kartu tento konzument nebo podržení termínu (klíč stažení končí `:moot:{id}`)? Původce dává příčina události. */
    private function withdrawnHere(Proposal $card): bool
    {
        $withdrawn = $this->log->latest(ProposalWithdrawn::class, $card->id);
        $key = $withdrawn === null ? null : DB::table('action_invocations')->where('id', $withdrawn->causationId)->value('idempotency_key');

        return is_string($key) && str_ends_with($key, ":moot:{$card->id}");
    }
}
