<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Events\AnswerRelayRequested;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Jedna odpověď řemeslníka, jeden odesílatel k zákazníkovi (#1819; zakladatel 24. 12. 2026: „Ano, opravit hned jako jádro
 * (Doporučeno)“, „chce to vyresit duvod a ne lepit hot fix“). Kdo je odesílatelem, říká {@see CustomerFollowUp::relaysNow()}:
 * navazující tah, ledaže zprávu zákazníkovi nese karta z provedení odpovědi ({@see RelayedAnswers::sentByCard()}).
 *
 * Tahle třída je jediné místo, které říká druhou půlku: zákazníkovi místnosti už k odpovědi řemeslníka zpráva odchází,
 * nebo čeká. Dokud to platí, nikdo jiný (tah řemeslníka, Hlídač) ho vlastní zprávou neosloví, ať je odesílatelem kdokoli:
 *
 * - {@see self::running()}: odpověď se teprve předává. Navazující tah ji má předat a neskončil ({@see self::toRelay()}),
 *   nebo je zapsaná a její příkaz ještě běží ({@see self::settling()}), takže odesílatel se teprve ukáže;
 * - {@see self::waiting()}: zpráva z odpovědi čeká na řemeslníka, ať ji založil navazující tah, nebo provedení odpovědi
 *   (po slevě ťuknutím karta „Poslat nabídku?“). Platí podle stavu karty, ne podle hodin: dokud čeká, drží.
 *
 * Stejný výběr čte tah zákazníka (`in_flight`: co mu ještě nikdo nepředal a co čeká na odeslání) i `write_customer`
 * (`WaitingOwnText`). Režim navazujícího tahu (`$mode`) dává volající z modulu, jádro tahu režimy nezná. Čte ve firmě
 * z `CompanyContext::run()` volajícího.
 */
final readonly class AnswerRelay
{
    /**
     * Jak dlouho od odpovědi se čeká na navazující tah, který ještě nevznikl nebo neskončil: co je starší, předat nešlo,
     * řeší to předání řemeslníkovi a další zprávu to nedrží. Jediné číslo pro `in_flight` i pro `write_customer`.
     */
    public const int MINUTES = 60;

    /**
     * Fakt pro model, ne pokyn: zpráva odejít nemusí, řemeslník ji může odmítnout, takže z ní nejde nic slíbit. Znění
     * z review PR #2361, čeká na schválení zakladatele. TODO(#746): bez evalu.
     */
    public const string ANSWERED = 'Řemeslník už odpověděl. Zpráva s jeho odpovědí zákazníkovi ještě neodešla: jestli a kdy odejde, rozhodne řemeslník.';

    /** Stav předání jedné odpovědi ({@see self::state()}): zpráva s ní čeká na souhlas řemeslníka. */
    public const string WAITS = 'waits';

    /** Stav předání: zpráva s odpovědí zákazníkovi odešla nebo odchází. */
    public const string SENT = 'sent';

    /** Stav předání: od odpovědi zákazníkovi nějaká zpráva odešla, ale která odpověď nese, se z vazeb neví. */
    public const string UNLINKED = 'unlinked';

    /** Stav předání: zákazník od odpovědi nic nedostal a nic z ní na řemeslníka nečeká. */
    public const string NOTHING = 'nothing';

    /** Zpráva s odpovědí se teprve připravuje ({@see self::running()}); jen ve {@see self::factsFor()}. */
    public const string PREPARING = 'preparing';

    /**
     * Stav předání slovy pro model: fakt, ne pokyn. Má ho Hlídač u odpovědi ve složce (#1819, zakladatel 24. 12. 2026: „Ano,
     * ať to vidí (Doporučeno)“) i tah řemeslníka u karty v historii ({@see self::factsFor()}). TODO(#746): bez evalu.
     */
    public const array FACTS = [
        self::PREPARING => 'Zpráva s touhle odpovědí se teprve připravuje, zákazník ji ještě nedostal.',
        self::WAITS => 'Zpráva s touhle odpovědí čeká na souhlas řemeslníka, zákazník ji ještě nedostal.',
        self::SENT => 'Zpráva s touhle odpovědí zákazníkovi už odešla nebo odchází.',
        self::UNLINKED => 'Po téhle odpovědi zákazníkovi nějaká zpráva odešla; jestli v ní ta odpověď byla, z tohohle nevíš.',
        self::NOTHING => 'Po téhle odpovědi zákazník žádnou zprávu nedostal a žádná s ní nečeká na souhlas řemeslníka.',
    ];

    public function __construct(
        private CustomerFollowUp $followUp,
        private TurnFollowUps $turns,
        private EventLog $events,
        private RelayedAnswers $answers,
        private CustomerOutbox $outbox,
    ) {}

    /**
     * Odpovědi řemeslníka, které zákazníkovi místnosti `$roomId` (i sloučených) předá navazující tah režimu `$mode` a ten
     * ještě neskončil; okno {@see self::MINUTES} minut před `$at`. Navazující tah odpověď předá, když ji předává karta
     * ({@see CustomerFollowUp::relaysNow()}), nebo když ji Bára slíbila při zavření předání v rozhovoru
     * (`AnswerRelayRequested`), a nic mu nebrání ({@see CustomerFollowUp::obstacle()}: s překážkou tah nevznikne a
     * zákazníkovi píše Bára z rozhovoru s řemeslníkem).
     *
     * @return list<Proposal>
     */
    public function toRelay(string $companyId, string $roomId, AssistantMode $mode, CarbonInterface $at): array
    {
        return $this->relayedByTurn($companyId, $this->answered($roomId, $at), $mode);
    }

    /**
     * Z odpovědí `$answered` ty, které předá navazující tah ({@see self::toRelay()}).
     *
     * @param  list<Proposal>  $answered
     * @return list<Proposal>
     */
    private function relayedByTurn(string $companyId, array $answered, AssistantMode $mode): array
    {
        $promised = $this->events->latestOf(AnswerRelayRequested::class, array_map(fn (Proposal $card): string => $card->id, $answered));

        return array_values(array_filter($answered, fn (Proposal $card): bool => ! $card->erased()
            && (isset($promised[$card->id]) || $this->followUp->relaysNow($card, settled: $this->followUp->waitsForCommand($card)))
            && $this->followUp->obstacle($card, $mode) === null
            && ! $this->turns->ended($companyId, $card->id)));
    }

    /** Předává se právě zákazníkovi místnosti `$roomId` (i sloučených) odpověď řemeslníka a zpráva z ní ještě není? */
    public function running(string $companyId, string $roomId, AssistantMode $mode): bool
    {
        $answered = $this->answered($roomId, CarbonImmutable::now());

        return $this->relayedByTurn($companyId, $answered, $mode) !== [] || array_any($answered, fn (Proposal $card): bool => $this->settling($card));
    }

    /**
     * Zprávy zákazníkovi místnosti `$roomId` (i sloučených), které vznikly z odpovědi řemeslníka a čekají na něj, od
     * nejstarší: `card` je čekající karta se zprávou, `answer` odpověď, ze které vznikla. Kartu založil buď navazující
     * tah té odpovědi, nebo její provedení (`follows_id`), a pak jen u odpovědi, která se zákazníkovi předává
     * ({@see RelayedAnswers::toCustomer()}). Karta bez zprávy zákazníkovi tu není. Čí zákazník to je, říká tah, ze kterého
     * karta je: databáze vrátí jen karty z tahů nad jeho místnostmi ({@see TurnFollowUps::relayedOver()}), ne všechny otevřené
     * karty firmy (čte se při každém tahu zákazníka).
     *
     * @return list<array{answer: Proposal, card: Proposal}>
     */
    public function waiting(string $companyId, string $roomId): array
    {
        $open = Proposal::query()->whereIn('status', ProposalStatus::open())->orderBy('created_at')->orderBy('id');
        $cards = $this->turns->relayedOver($open, RoomRedirect::merged($roomId))->get()
            ->filter(fn (Proposal $card): bool => $this->answers->messageOf($card) !== null);
        $waiting = [];
        foreach ($cards as $card) {
            $answer = $this->answerOf($companyId, $card);
            if ($answer !== null && ! $answer->erased()) {
                $waiting[] = ['answer' => $answer, 'card' => $card];
            }
        }

        return $waiting;
    }

    /**
     * Odpověď řemeslníka na tutéž žádost, jakou nese `$request` (obsah nové otázky), ze které zpráva zákazníkovi čeká na jeho
     * souhlas (#1819, živé přehrání PR #2361): druhá otázka by se ho ptala na to, co už rozhodl, a hrozila by druhá sleva.
     * `null` = nová věc. Kartu `$withdrawn` nová odpověď stahuje, takže na ni nikdo nečeká.
     *
     * Na rozdíl od otázky, která teprve čeká, vyřízená novou věc nepokryje: další tah po ní už nevznikne. Proto stejnou
     * žádost dělá jen údaj, který přesně říká, co zákazník chce, dnes procento slevy, u téhož tématu. Bez něj („a pátek by
     * šel?“, sleva v korunách) je žádost vždy nová. Text kód nečte (ADR 0041) a druh první otázky nerozhoduje.
     *
     * @param  array<string, mixed>  $request
     */
    public function answerTo(AssistantTurn $turn, array $request, ?string $withdrawn = null): ?Proposal
    {
        if (! isset($request['requested_discount_bp'])) {
            return null;
        }
        $waiting = CompanyContext::run($turn->companyId, fn (): array => $this->waiting($turn->companyId, $turn->subjectId));
        $same = array_find($waiting, fn (array $waits): bool => $waits['card']->id !== $withdrawn && $this->asksSame($waits['answer'], $request));

        return $same === null ? null : $same['answer'];
    }

    /**
     * Totéž téma a totéž procento; jiná nabídka nebo její jiná verze shodu ruší, když ji nesou obě žádosti.
     *
     * @param  array<string, mixed>  $request
     */
    private function asksSame(Proposal $answer, array $request): bool
    {
        $asked = $answer->payload;
        $topic = $this->answers->topic($answer);

        return $topic !== null && $topic === ($request['topic_kind'] ?? null)
            && ($asked['requested_discount_bp'] ?? null) === $request['requested_discount_bp']
            && ! array_any(['quote_id', 'quote_revision_id'], fn (string $field): bool => isset($asked[$field], $request[$field]) && $asked[$field] !== $request[$field]);
    }

    /**
     * Jak je na tom předání odpovědi `$answer` zákazníkovi (#1819, zakladatel 24. 12. 2026 k tomu, jestli má Hlídač vidět,
     * zda zákazník odpověď už dostal, čeká na ano řemeslníka, nebo nedostal nic: „Ano, ať to vidí (Doporučeno)“). Zprávu
     * s odpovědí pozná podle vazby, ne podle času: nese ji karta z provedení odpovědi nebo z jejího navazujícího tahu, nebo ji
     * ten tah poslal rovnou. Zpráva bez vazby (odpověď na jiný dotaz, zpráva z rozhovoru s řemeslníkem, spojená zpráva jiného navazujícího tahu) je jen
     * {@see self::UNLINKED}. Čekající zpráva má přednost: dokud čeká, zákazník odpověď nemá.
     */
    public function state(Proposal $answer): string
    {
        $room = $this->followUp->room($answer);
        if ($room === null) {
            return self::NOTHING;
        }
        $turn = $this->turns->relaying($answer->company_id, $answer->id);
        $cards = Proposal::query()->where('follows_id', $answer->id)->when($turn !== null, fn ($cards) => $cards->orWhere('turn_id', $turn?->id))->get()
            ->filter(fn (Proposal $card): bool => $this->answers->messageOf($card) !== null);
        if ($cards->contains(fn (Proposal $card): bool => in_array($card->status, ProposalStatus::open(), true))) {
            return self::WAITS;
        }
        if ($this->sentByTurn($turn) || $cards->contains(fn (Proposal $card): bool => $this->sentFrom($card, $room))) {
            return self::SENT;
        }

        return $answer->answered_at !== null && $this->outbox->sentSince($room, $answer->answered_at) ? self::UNLINKED : self::NOTHING;
    }

    /**
     * Jak je na tom předání zákazníkovi u těch z karet `$cards`, na které řemeslník odpověděl a jejichž odpověď se zákazníkovi
     * předává: ťuknutím ({@see RelayedAnswers::toCustomer()}), nebo slovy v rozhovoru (`AnswerRelayRequested`). Ostatní karty
     * chybí. Z dat, ne z toho, co Bára dřív řekla: živě řemeslníkovi tvrdila, že slevu předala, když zpráva čekala na něj.
     *
     * @param  list<Proposal>  $cards
     * @return array<string, string> fakt pro model ({@see self::FACTS}) podle ID karty
     */
    public function factsFor(string $companyId, array $cards, AssistantMode $mode): array
    {
        $asked = array_values(array_filter($cards, fn (Proposal $card): bool => $card->answerWords() !== null && ! $card->erased() && $this->answers->fromCustomerTurn($card)));
        $promised = $this->events->latestOf(AnswerRelayRequested::class, array_map(fn (Proposal $card): string => $card->id, $asked));
        $since = CarbonImmutable::now()->subMinutes(self::MINUTES);
        $facts = [];
        foreach ($asked as $card) {
            if (! isset($promised[$card->id]) && ! $this->answers->toCustomer($card)) {
                continue;
            }
            $state = $this->state($card);
            $preparing = $state !== self::WAITS && $state !== self::SENT && $card->answered_at?->greaterThanOrEqualTo($since) === true
                && $this->relayedByTurn($companyId, [$card], $mode) !== [];
            $facts[$card->id] = self::FACTS[$preparing ? self::PREPARING : $state];
        }

        return $facts;
    }

    /** Poslal navazující tah `$turn` odpověď zákazníkovi rovnou? Šablona odpověď nenese. */
    private function sentByTurn(?AssistantTurn $turn): bool
    {
        return $turn !== null && RoomMessage::kept()->where('idempotency_key', 'like', TurnKey::ofTurn($turn->id).'%')->whereNull('template')->exists();
    }

    /**
     * Odešla zákazníkovi zpráva z karty `$card`? Schválenou odpověď drží karta (`room_messages.proposal_id`). Karta
     * z provedení posílá zprávu svým příkazem pod vlastním klíčem (nabídka): tam platí schválená karta a zpráva od jejího schválení.
     */
    private function sentFrom(Proposal $card, string $room): bool
    {
        return RoomMessage::kept()->where('proposal_id', $card->id)->exists()
            || ($card->follows_id !== null && $card->outcome === SettlementOutcome::Approved && $card->answered_at !== null && $this->outbox->sentSince($room, $card->answered_at));
    }

    /**
     * Odpověď, kterou karta zákazníkovi předává, je zapsaná a její příkaz ještě neskončil: jestli ji předá navazující tah,
     * karta z provedení, nebo nikdo (příkaz neprošel), se teprve ukáže.
     */
    private function settling(Proposal $answer): bool
    {
        return ! $answer->erased() && $answer->settled_at === null && $this->answers->toCustomer($answer) && $this->followUp->waitsForCommand($answer);
    }

    /** Odpověď řemeslníka, ze které karta `$card` vznikla: z jejího provedení, nebo z jejího navazujícího tahu; jinak `null`. */
    private function answerOf(string $companyId, Proposal $card): ?Proposal
    {
        if ($card->follows_id !== null) {
            $answer = Proposal::query()->find($card->follows_id);

            return $answer !== null && $this->answers->toCustomer($answer) ? $answer : null;
        }
        $followed = $card->turn_id === null ? null : $this->turns->followedBy($companyId, $card->turn_id);

        return $followed === null ? null : Proposal::query()->find($followed);
    }

    /**
     * Karty zákazníka místnosti `$roomId` (i sloučených), na které řemeslník odpověděl v posledních {@see self::MINUTES}
     * minutách před `$at`. Čí zákazník to je, říká subjekt karty ({@see CustomerFollowUp::room()}, i po přesměrování).
     *
     * @return list<Proposal>
     */
    private function answered(string $roomId, CarbonInterface $at): array
    {
        $room = RoomRedirect::resolve($roomId)->id;

        return array_values(Proposal::query()
            ->where('answered_at', '>=', $at->toImmutable()->utc()->subMinutes(self::MINUTES)->format('Y-m-d H:i:s.uP'))
            ->orderBy('answered_at')->orderBy('id')->get()
            ->filter(fn (Proposal $card): bool => $this->followUp->room($card) === $room)->all());
    }
}
