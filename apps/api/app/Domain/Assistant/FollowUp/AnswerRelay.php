<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Events\AnswerRelayRequested;
use App\Domain\Proposals\Events\ProposalAnswered;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomRedirect;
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

    /** Stav předání jedné odpovědi ({@see self::state()}): zpráva s ní čeká na souhlas řemeslníka. */
    public const string WAITS = 'waits';

    /** Stav předání: zákazníkovi od odpovědi odešla zpráva. */
    public const string SENT = 'sent';

    /** Stav předání: zákazník od odpovědi nic nedostal a nic z ní na řemeslníka nečeká. */
    public const string NOTHING = 'nothing';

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
        $answered = $this->answered($roomId, $at);
        $promised = $this->events->latestOf(AnswerRelayRequested::class, array_map(fn (Proposal $card): string => $card->id, $answered));

        return array_values(array_filter($answered, fn (Proposal $card): bool => ! $card->erased()
            && (isset($promised[$card->id]) || $this->followUp->relaysNow($card, settled: $this->followUp->waitsForCommand($card)))
            && $this->followUp->obstacle($card, $mode) === null
            && ! $this->turns->ended($companyId, $card->id)));
    }

    /** Předává se právě zákazníkovi místnosti `$roomId` (i sloučených) odpověď řemeslníka a zpráva z ní ještě není? */
    public function running(string $companyId, string $roomId, AssistantMode $mode): bool
    {
        $now = CarbonImmutable::now();

        return $this->toRelay($companyId, $roomId, $mode, $now) !== []
            || array_any($this->answered($roomId, $now), fn (Proposal $card): bool => $this->settling($card));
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
     * Jak je na tom předání odpovědi `$answer` zákazníkovi (#1819, zakladatel 24. 12. 2026 k tomu, jestli má Hlídač vidět,
     * zda zákazník odpověď už dostal, čeká na ano řemeslníka, nebo nedostal nic: „Ano, ať to vidí (Doporučeno)“). Čekající
     * zpráva má přednost: dokud čeká, zákazník odpověď nemá, i kdyby mu mezitím odešlo něco jiného.
     */
    public function state(Proposal $answer): string
    {
        $room = $this->followUp->room($answer);

        return match (true) {
            $room === null => self::NOTHING,
            array_any($this->waiting($answer->company_id, $room), fn (array $waiting): bool => $waiting['answer']->id === $answer->id) => self::WAITS,
            $this->sent($answer, $room) => self::SENT,
            default => self::NOTHING,
        };
    }

    /**
     * Odešla zákazníkovi místnosti `$roomId` od odpovědi řemeslníka `$answer` zpráva, která pořád platí
     * ({@see CustomerOutbox::sentSince()})? Jedna definice pro navazující tah, který smí mlčet (`skip_customer_reply`),
     * i pro stav předání. Která zpráva to byla, neříká: počítá se i odpověď na jeho další dotaz.
     */
    public function sent(Proposal $answer, string $roomId): bool
    {
        // Čas události s mikrosekundami; `answered_at` má jen sekundy a vzal by i zprávu z téže sekundy před odpovědí.
        $answered = $this->events->latest(ProposalAnswered::class, $answer->id)->occurredAt ?? $answer->answered_at;

        return $answered !== null && $this->outbox->sentSince(RoomRedirect::resolve($roomId)->id, $answered);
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
