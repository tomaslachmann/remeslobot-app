<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Events\AnswerRelayRequested;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Rooms\RoomRedirect;
use Carbon\CarbonImmutable;

/**
 * Jedna odpověď řemeslníka, jeden odesílatel k zákazníkovi (#1819; zakladatel 24. 12. 2026: „Ano, opravit hned jako jádro
 * (Doporučeno)“, „chce to vyresit duvod a ne lepit hot fix“). Kdo zákazníkovi po odpovědi řemeslníka píše, říkají dvě
 * místa nad stejnými fakty:
 *
 * - {@see CustomerFollowUp::relaysNow()}: odpověď předá navazující tah, ledaže zprávu zákazníkovi nese karta z provedení
 *   odpovědi ({@see RelayedAnswers::sentByCard()}); pak je odesílatelem ta karta a tah nevznikne;
 * - tahle třída: odpověď, kterou navazující tah zákazníkovi místnosti předává (má ji předat a ještě neskončil), nebo
 *   kterou předal na kartu, jež čeká na ano řemeslníka. Dokud to trvá, nikdo jiný (tah řemeslníka, Hlídač) téhož zákazníka
 *   vlastní zprávou neosloví: jinak by k jedné odpovědi čekaly dvě karty a zákazník by dostal dvě podobné zprávy.
 *
 * Navazující tah odpověď předá, když ji předává karta ({@see CustomerFollowUp::relaysNow()}), nebo když ji Bára slíbila
 * při zavření předání v rozhovoru (`AnswerRelayRequested`), a nic mu nebrání ({@see CustomerFollowUp::obstacle()}: s překážkou
 * tah nevznikne a zákazníkovi píše Bára z rozhovoru s řemeslníkem). Okno {@see self::MINUTES} minut od odpovědi: co je
 * starší a tah k tomu neskončil, předat nešlo a další zprávu to nedrží.
 *
 * Režim navazujícího tahu (`$mode`) dává volající z modulu, jádro tahu režimy nezná. Čte ve firmě z `CompanyContext::run()`
 * volajícího.
 */
final readonly class AnswerRelay
{
    public const int MINUTES = 60;

    public function __construct(
        private CustomerFollowUp $followUp,
        private TurnFollowUps $turns,
        private EventLog $events,
        private RelayedAnswers $answers,
    ) {}

    /** Předává právě navazující tah režimu `$mode` zákazníkovi místnosti `$roomId` (i sloučených) odpověď řemeslníka: vznikne, nebo běží? */
    public function running(string $companyId, string $roomId, AssistantMode $mode): bool
    {
        return array_any($this->relayed($roomId, $mode), fn (Proposal $answered): bool => ! $this->turns->ended($companyId, $answered->id));
    }

    /**
     * Nejstarší čekající karta se zprávou zákazníkovi, kterou založil navazující tah s odpovědí řemeslníka zákazníkovi
     * místnosti `$roomId` (i sloučených); `null`, když žádná nečeká.
     */
    public function waitingCard(string $companyId, string $roomId, AssistantMode $mode): ?Proposal
    {
        $turns = array_merge([], ...array_map(fn (Proposal $answered): array => $this->turns->endedIds($companyId, $answered->id), $this->relayed($roomId, $mode)));

        return $turns === [] ? null : Proposal::query()->whereIn('turn_id', $turns)->whereIn('status', ProposalStatus::open())
            ->orderBy('created_at')->orderBy('id')->get()->first(fn (Proposal $card): bool => $this->answers->messageOf($card) !== null);
    }

    /**
     * Odpovědi z posledních {@see self::MINUTES} minut, které zákazníkovi místnosti předává navazující tah. Čí zákazník
     * to je, říká subjekt karty ({@see CustomerFollowUp::room()}, i po přesměrování místnosti).
     *
     * @return list<Proposal>
     */
    private function relayed(string $roomId, AssistantMode $mode): array
    {
        $room = RoomRedirect::resolve($roomId)->id;
        $answered = Proposal::query()
            ->where('answered_at', '>=', CarbonImmutable::now()->utc()->subMinutes(self::MINUTES)->format('Y-m-d H:i:s.uP'))
            ->orderBy('answered_at')->orderBy('id')->get()
            ->filter(fn (Proposal $card): bool => $this->followUp->room($card) === $room)->values()->all();
        $promised = $this->events->latestOf(AnswerRelayRequested::class, array_values(array_map(fn (Proposal $card): string => $card->id, $answered)));

        return array_values(array_filter($answered, fn (Proposal $card): bool => ! $card->erased()
            && (isset($promised[$card->id]) || $this->followUp->relaysNow($card, settled: $this->followUp->waitsForCommand($card)))
            && $this->followUp->obstacle($card, $mode) === null));
    }
}
