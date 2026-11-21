<?php

namespace Tests\Support\Assistant\Silence;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Decisions\Reject\RejectDecision;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\Watcher\Cards\DailyCards;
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
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Limits\Initiated\InitiatedLimit;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;

/**
 * Simulace 90 dní pro test ticha (#248): podněty a stráže jádra se skutečnými akcemi, s myšlením, které chce
 * mluvit pokaždé. Každý myslící tah, který podněty vezme, se zeptá řemeslníka novou otázkou (`ask_for_decision`
 * přes skutečnou bránu a nástroj, jako v jádru tahu) a nad místností zákazníkovi zahájí zprávu přes odchozí zprávy
 * s původem `assistant`, jako to dělá Hlídač. Model se nevolá: rozhodnutí „mluv“ je pevné, takže výsledek je horní
 * odhad toho, co pustí samy stráže, a test je rychlý a deterministický (pevný seed událostí).
 *
 * Čas běží přes {@see Outbound::at()}, které posune hodiny PHP i databáze (`travelTo` hodiny databáze neposune).
 * Pořadí dne: ranní porada v 7:00, události od 8 do 17 h, večerní porada v 18:00; víkend bez událostí.
 *
 * Mimo simulaci: pojistky nástroje `send_customer_template` (jedna zpráva na tah, stejná šablona jednou za den) jsou
 * přísnější než odchozí zprávy, proto jde zpráva rovnou do odchozích zpráv a odhad je horní. TODO(#194): dohody
 * `never_initiate` simulace nemá, vynucené dohody ještě nejsou.
 */
final class SilenceSimulation
{
    public const int DAYS = 90;

    public const int SEED = 248;

    /** Pondělí; den firmy v Praze. */
    private const string FIRST_DAY = '2026-11-09';

    /** @var list<SilenceDay> */
    public array $days = [];

    /** Odmítnuté otázky (brána, třeba strop karet). */
    public int $refusedQuestions = 0;

    /** Podněty, které stráž nepustila hned (sloučené do porady). */
    public int $mergedCues = 0;

    private int $calls = 0;

    /** @param  list<string>  $rooms */
    private function __construct(private readonly Company $company, private readonly array $rooms) {}

    public static function run(SilenceArchetype $archetype): self
    {
        Outbound::at(self::FIRST_DAY.' 06:00');
        $company = Companies::create('Test ticha');
        Companies::addMember($company, Companies::user());
        $rooms = array_map(fn (int $i) => Outbound::customer($company, 'sms', sprintf('+420731%06d', $i))['room'], range(1, $archetype->subjects));
        $simulation = new self($company, $rooms);

        mt_srand(self::SEED);
        try {
            foreach (range(0, self::DAYS - 1) as $offset) {
                $simulation->day(CarbonImmutable::parse(self::FIRST_DAY, 'Europe/Prague')->addDays($offset), $archetype);
            }
        } finally {
            mt_srand();
        }

        return $simulation;
    }

    private function day(CarbonImmutable $date, SilenceArchetype $archetype): void
    {
        if (! $date->isWeekend()) {
            $this->briefing($date->setTime(7, 0), morning: true);
            $slot = intdiv(9 * 60, $archetype->eventsPerDay);
            foreach (range(0, $archetype->eventsPerDay - 1) as $i) {
                Outbound::at($date->setTime(8, 0)->addMinutes($i * $slot + mt_rand(0, $slot - 1))->format('Y-m-d H:i'));
                $this->event($this->rooms[mt_rand(0, count($this->rooms) - 1)]);
            }
            $this->briefing($date->setTime(18, 0), morning: false);
        }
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
            $this->mergedCues++;
        }
    }

    /** Myslící tah nad subjektem: vezme čekající podněty a mluví, řemeslníkovi i zákazníkovi. */
    private function think(string $subjectType, string $subjectId): void
    {
        $turnId = (string) Str::uuid7();
        // Tah z podnětů bez vstupů ze zpráv, zapsaný rovnou jako doběhlý (jako `Turns::finished`): model se nevolá.
        DB::connection(Connections::OWNER)->table('assistant_turns')->insert([
            'id' => $turnId, 'company_id' => $this->company->id, 'mode' => AssistantMode::Watcher->value, 'subject_type' => $subjectType,
            'subject_id' => $subjectId, 'trigger' => CueStart::TRIGGER, 'agent_version' => 'test-1', 'state' => 'done', 'created_at' => now(), 'updated_at' => now(),
        ]);
        if (CompanyActions::run($this->company, new TakeCues($subjectType, $subjectId, $turnId))->data['cue_ids'] === []) {
            return;
        }
        $turn = new AssistantTurn($turnId, $this->company->id, AssistantMode::Watcher, $subjectType, $subjectId, null, null, 'test-1', now()->toImmutable(), CueStart::TRIGGER);
        $this->ask($turn);

        if ($subjectType === RoomTurnSubject::NAME) {
            Outbound::send($this->company, $subjectId, new ReminderTemplate, InitiatedBy::Assistant);
            Outbound::dispatch();
        }
    }

    /** Otázka řemeslníkovi přes bránu, rozhodnutí a nástroj jako v jádru tahu (`ToolCalls`), bez deníku tahu. */
    private function ask(AssistantTurn $turn): void
    {
        $call = new ToolCall('call_'.++$this->calls, AskForDecisionTool::NAME, json_encode(['topic_kind' => 'other', 'question' => "Mám u zakázky udělat krok {$this->calls}?"], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $verdict = app(ToolGate::class)->decide($call, $turn);
        if ($verdict->decision === RejectDecision::NAME) {
            $this->refusedQuestions++;

            return;
        }
        $mode = app(TurnModes::class)->of(AssistantMode::Watcher);
        $key = TurnKey::call($turn->id, 1, 0);
        $outcome = app(GateDecisions::class)->get($verdict->decision)->apply($call, new ToolRun($turn, $key, $mode->actor($turn)->under($verdict->ceiling)), $verdict);
        $mode->handOver($turn, $key, $outcome);
    }

    private function measure(LocalDate $date): SilenceDay
    {
        return CompanyContext::run($this->company->id, function () use ($date): SilenceDay {
            $day = $this->company->timezone->days($date, $date);
            $proposals = Proposal::query()->where('created_at', '>=', $day->start)->where('created_at', '<', $day->end);
            $sent = array_map(fn (string $room) => app(InitiatedLimit::class)->sentOn($room, (string) $date), $this->rooms);

            return new SilenceDay(
                (string) $date,
                app(DailyCards::class)->on($date),
                (clone $proposals)->where('type', NoticeType::NAME)->count(),
                (clone $proposals)->whereNull('turn_id')->where('payload->kind', InitiatedLimit::NAME)->count(),
                max($sent),
                array_sum($sent),
            );
        });
    }
}
