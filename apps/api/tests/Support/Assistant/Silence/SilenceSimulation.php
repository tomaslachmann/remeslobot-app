<?php

namespace Tests\Support\Assistant\Silence;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Decisions\Reject\RejectDecision;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\Watcher\Cards\DailyCardCap;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Events\Consumer;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateKind;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\Assistant\Turns;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Rules;

/**
 * Simulace 90 dní pro test ticha (#248): podněty, stráže a stropy jádra se skutečnými akcemi, s myšlením, které chce
 * mluvit pokaždé. Každý myslící tah, který podněty vezme, se zeptá řemeslníka {@see self::QUESTIONS_PER_TURN} novými
 * otázkami (`ask_for_decision` přes skutečnou bránu a nástroj, jako v jádru tahu) a nad místností zákazníkovi
 * {@see self::MESSAGES_PER_TURN}krát zahájí zprávu přes odchozí zprávy s původem `assistant`, jako to dělá Hlídač.
 * Model se nevolá: rozhodnutí „mluv“ je pevné, takže výsledek je horní odhad toho, co pustí samy stráže, a test je
 * rychlý a deterministický (vlastní generátor s pevným seedem).
 *
 * Oba stropy se tím opravdu zkoušejí (review #1328, S1): každý archetyp má za pracovní den víc myslících tahů krát
 * otázek než strop karet a víc událostí než místností, takže aspoň jedna místnost dostane přes dva tahy víc pokusů
 * o zprávu než strop zpráv.
 *
 * Na konci každého dne doběhne konzument otázek ke staženým zprávám (`rooms.outbound_questions`), takže otázky bez tahu
 * („Poslat i tak“, „Poslat znovu?“, víkendové připomínky) vzniknou jako v provozu, jen s posunem na konec dne. Ostatní
 * konzumenti logu neběží: na žádném z nich nestojí další krok simulace ani tvrzení o N a M, a běh má zůstat krátký
 * (orchestrátor 22. 11. 2026: konzumenty jen tam, kde na nich další krok závisí).
 *
 * Ke subjektům archetypu patří navíc jeden zákazník s dohodou „nikdy nezahajuj“ ({@see self::$banned}, #1619): myšlení chce
 * mluvit i u něj, ale zahájená zpráva mu odejít nesmí.
 *
 * Čas běží přes {@see Outbound::at()}, které posune hodiny PHP i databáze (`travelTo` hodiny databáze neposune).
 * Pořadí dne: ranní porada v 7:00, události od 8 do 17 h, večerní porada v 18:00; víkend bez událostí.
 *
 * Mimo simulaci: pojistky nástroje `send_customer_template` (jedna zpráva na tah, stejná šablona jednou za den) jsou
 * přísnější než odchozí zprávy, proto jde zpráva rovnou do odchozích zpráv a odhad je horní. Podněty z událostí (karta vznikla, zpráva stažena), které
 * by v provozu založil konzument podnětů a vzbudily by tah hned, simulace nemá. Tvrzení o N a M to neoslabuje, stropy
 * drží bez ohledu na počet tahů, ale vypsané počty karet, odmítnutých otázek a pokusů o zprávu nejsou horní odhad pokusů.
 */
final class SilenceSimulation
{
    public const int DAYS = 90;

    public const int SEED = 248;

    public const int QUESTIONS_PER_TURN = 2;

    public const int MESSAGES_PER_TURN = 2;

    /** Výsledek otázky, kterou odmítl denní strop karet. */
    public const string REFUSED = 'Otázku nešlo položit: '.DailyCardCap::FULL;

    /** Konzument logu, který zakládá otázky ke staženým zprávám. */
    private const string WITHDRAWAL_QUESTIONS = 'rooms.outbound_questions';

    /** Pondělí; den firmy v Praze. */
    private const string FIRST_DAY = '2026-11-09';

    /** Stavy zprávy, která k zákazníkovi odešla; vypsané zvlášť, ať měření nečte stejný kód jako strop. */
    private const array LEFT = ['dispatching', 'sent', 'unknown', 'delivered', 'read'];

    /** @var list<SilenceDay> */
    public array $days = [];

    /** Otázky, které vznikly jako karta. */
    public int $askedQuestions = 0;

    /** Otázky, které odmítl denní strop karet. */
    public int $refusedQuestions = 0;

    /** Podněty z událostí, které stráž nepustila hned (sloučené do porady nebo odložené). */
    public int $guardedCues = 0;

    /** Pokusy zahájit zprávu zákazníkovi. */
    public int $messageAttempts = 0;

    /** Z nich pokusy u zákazníka s dohodou „nikdy nezahajuj“. */
    public int $bannedAttempts = 0;

    /** @var list<string> výsledky otázek, které nejsou ani karta, ani odmítnutí stropem */
    public array $unexpected = [];

    private int $calls = 0;

    private readonly EventConsumers $withdrawals;

    /** @param  list<string>  $rooms  místnosti zákazníků, i toho s „nikdy nezahajuj“ (`$banned`) */
    private function __construct(private readonly Company $company, private readonly array $rooms, private readonly string $banned, private readonly Randomizer $random)
    {
        /** @var iterable<Consumer> $consumers */
        $consumers = app()->tagged(EventsServiceProvider::CONSUMERS);
        $questions = array_values(array_filter(iterator_to_array($consumers, false), fn (Consumer $consumer) => $consumer->name() === self::WITHDRAWAL_QUESTIONS))
            ?: throw new LogicException('Konzument '.self::WITHDRAWAL_QUESTIONS.' není v registru.');
        $this->withdrawals = new EventConsumers($questions, app(EventLog::class));
    }

    public static function run(SilenceArchetype $archetype): self
    {
        Outbound::at(self::FIRST_DAY.' 06:00');
        $company = Companies::create('Test ticha');
        Companies::addMember($company, Companies::user());
        $customers = array_map(fn (int $i) => Outbound::customer($company, 'sms', sprintf('+420731%06d', $i)), range(1, $archetype->subjects + 1));
        $banned = $customers[$archetype->subjects];
        Rules::agree($company, NeverInitiateKind::NAME, PersonScopeType::NAME, $banned['person'], Rules::COMPOSED, ['forbids' => true]);
        $simulation = new self($company, array_column($customers, 'room'), $banned['room'], new Randomizer(new Mt19937(self::SEED)));

        foreach (range(0, self::DAYS - 1) as $offset) {
            $simulation->day(CarbonImmutable::parse(self::FIRST_DAY, 'Europe/Prague')->addDays($offset), $archetype);
        }

        return $simulation;
    }

    /**
     * Návrhy, které za celou simulaci založil kód bez tahu (`WeekendQuestion`, `ResendQuestion`, „Poslat i tak“…),
     * podle druhu a druhu obsahu; jen se měří (review #1328, L5).
     *
     * @return array<string, int> `typ` nebo `typ/druh obsahu` → počet
     */
    public function codeProposals(): array
    {
        $proposals = CompanyContext::run($this->company->id, fn () => Proposal::query()->whereNull('turn_id')->get(['type', 'payload'])->all());
        $counts = [];
        foreach ($proposals as $proposal) {
            $kind = $proposal->payload['kind'] ?? null;
            $key = is_string($kind) ? "{$proposal->type}/{$kind}" : $proposal->type;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }

    /** Zahájené zprávy, které za celou simulaci odešly zákazníkovi s dohodou „nikdy nezahajuj“. */
    public function bannedMessages(): int
    {
        return CompanyContext::run($this->company->id, fn () => $this->left()->where('room_id', $this->banned)->count());
    }

    private function day(CarbonImmutable $date, SilenceArchetype $archetype): void
    {
        if (! $date->isWeekend()) {
            $this->briefing($date->setTime(7, 0), morning: true);
            $slot = intdiv(9 * 60, $archetype->eventsPerDay);
            foreach (range(0, $archetype->eventsPerDay - 1) as $i) {
                Outbound::at($date->setTime(8, 0)->addMinutes($i * $slot + $this->random->getInt(0, $slot - 1))->format('Y-m-d H:i'));
                $this->event($this->rooms[$this->random->getInt(0, count($this->rooms) - 1)]);
            }
            $this->briefing($date->setTime(18, 0), morning: false);
        }
        // Otázky ke staženým zprávám („Poslat i tak“, „Poslat znovu?“, víkend) jednou za den; kroky dne na nich nezávisí.
        do {
            $asked = $this->withdrawals->run();
        } while ($asked > 0);
        $this->days[] = $this->measure(LocalDate::fromString($date->toDateString()));
    }

    private function briefing(CarbonImmutable $at, bool $morning): void
    {
        Outbound::at($at->format('Y-m-d H:i'));
        $briefing = CompanyContext::run($this->company->id, fn () => $morning
            ? app(Briefings::class)->morning(now()->toImmutable())
            : app(Briefings::class)->evening(now()->toImmutable()));
        CompanyActions::run($this->company, $briefing);
        $this->think(CueSubject::COMPANY, $this->company->id);
    }

    private function event(string $room): void
    {
        $id = CompanyActions::run($this->company, new RecordCue(RoomTurnSubject::NAME, $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $this->company->timezone->localDate(now())))->data['cue_id'];
        $status = CompanyContext::run($this->company->id, fn () => AssistantCue::query()->findOrFail($id)->status);
        if ($status === CueStatus::Pending) {
            $this->think(RoomTurnSubject::NAME, $room);
        } else {
            $this->guardedCues++;
        }
    }

    /** Myslící tah nad subjektem: vezme čekající podněty a mluví, řemeslníkovi i zákazníkovi. */
    private function think(string $subjectType, string $subjectId): void
    {
        // Tah z podnětů zapsaný rovnou jako doběhlý: model se nevolá.
        $turnId = Turns::finished($this->company, AssistantMode::Watcher, $subjectId, $subjectType, CueStart::TRIGGER);
        if (CompanyActions::run($this->company, new TakeCues($subjectType, $subjectId, $turnId))->data['cue_ids'] === []) {
            return;
        }
        $turn = new AssistantTurn($turnId, $this->company->id, AssistantMode::Watcher, $subjectType, $subjectId, null, null, 'test-1', now()->toImmutable(), CueStart::TRIGGER);
        foreach (range(0, self::QUESTIONS_PER_TURN - 1) as $index) {
            $this->ask($turn, $index);
        }

        if ($subjectType === RoomTurnSubject::NAME) {
            foreach (range(1, self::MESSAGES_PER_TURN) as $_) {
                $this->messageAttempts++;
                $this->bannedAttempts += $subjectId === $this->banned ? 1 : 0;
                Outbound::send($this->company, $subjectId, new ReminderTemplate, InitiatedBy::Assistant);
                Outbound::dispatch();
            }
        }
    }

    /** Otázka řemeslníkovi přes bránu, rozhodnutí a nástroj jako v jádru tahu (`ToolCalls`), bez deníku tahu. */
    private function ask(AssistantTurn $turn, int $index): void
    {
        $call = new ToolCall('call_'.++$this->calls, AskForDecisionTool::NAME, json_encode(['topic_kind' => 'other', 'question' => "Mám u zakázky udělat krok {$this->calls}?"], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $verdict = app(ToolGate::class)->decide($call, $turn);
        if ($verdict->decision === RejectDecision::NAME) {
            $this->unexpected[] = "brána: {$verdict->reason}";

            return;
        }
        $mode = app(TurnModes::class)->of(AssistantMode::Watcher);
        $key = TurnKey::call($turn->id, 1, $index);
        $outcome = app(GateDecisions::class)->get($verdict->decision)->apply($call, new ToolRun($turn, $key, $mode->actor($turn)->under($verdict->ceiling)), $verdict);
        $mode->handOver($turn, $key, $outcome);

        match (true) {
            ! $outcome->isError && $outcome->proposalId !== null => $this->askedQuestions++,
            $outcome->isError && $outcome->text === self::REFUSED => $this->refusedQuestions++,
            default => $this->unexpected[] = $outcome->text,
        };
    }

    /**
     * Počty dne přímo z tabulek návrhů a zpráv, ne přes `DailyCards` a `InitiatedLimit`, které strop samy drží (review
     * #1328, S2). Každý tah simulace je myslící, takže karta je tu každá otázka s tahem. Den zprávy je z jejího vzniku
     * v intervalu dne firmy, ne ze sloupce `local_date`, který plní kód stropu. Měří se po večerní poradě: co by do
     * tabulek toho dne přibylo později, se nezměří (dnes nic takového není).
     */
    private function measure(LocalDate $date): SilenceDay
    {
        return CompanyContext::run($this->company->id, function () use ($date): SilenceDay {
            $day = $this->company->timezone->days($date, $date);
            $proposals = Proposal::query()->where('created_at', '>=', $day->start)->where('created_at', '<', $day->end);
            /** @var list<int> $sent */
            $sent = $this->left()->where('created_at', '>=', $day->start)->where('created_at', '<', $day->end)
                ->groupBy('room_id')->selectRaw('count(*) as sent')->pluck('sent')->map(fn (mixed $count) => (int) $count)->all();

            return new SilenceDay(
                (string) $date,
                (clone $proposals)->whereNotNull('turn_id')->where('type', 'question')->count(),
                (clone $proposals)->where('type', 'notice')->count(),
                $sent === [] ? 0 : max($sent),
                array_sum($sent),
            );
        });
    }

    /** Zprávy zahájené parťákem, které k zákazníkovi odešly. */
    private function left(): Builder
    {
        return DB::table('room_messages')->where('direction', 'outbound')->where('initiated_by', InitiatedBy::Assistant->value)->whereIn('status', self::LEFT);
    }
}
