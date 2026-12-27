<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\WakeCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Rules;

uses(CleanDatabase::class);

beforeEach(fn () => Queue::fake([RunAssistantTurn::class]));

function schedulerCue(Company $company, string $subject, CueKind $kind, string $dueAt): array
{
    $due = Appointments::at($dueAt);

    return CompanyActions::run($company, new RecordCue('room', $subject, $kind, (string) Str::uuid7(), $due->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate($due)))->data;
}

function schedulerJobs(Company $company, string $type, string $id): int
{
    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->companyId === $company->id
        && $job->subjectType === $type && $job->subjectId === $id && $job->mode === AssistantMode::Watcher)->count();
}

function takeScheduled(Company $company, string $subject): array
{
    return CompanyActions::run($company, new TakeCues('room', $subject, (string) Str::uuid7()))->data['cue_ids'];
}

/*
| Situace | Výsledek |
|---|---|
| `revisit_at` zítra 9:00 | plánovač v 9:00 založí tah; `revisit` před časem nic |
*/
it('revisit_at zítra 9:00: plánovač v 9:00 založí tah; revisit před časem nic', function () {
    $company = Companies::create('Hájek podlahy');
    $subject = (string) Str::uuid7();
    $this->travelTo(Appointments::at('2026-11-09 09:00'));
    $revisit = schedulerCue($company, $subject, CueKind::Revisit, '2026-11-10 09:00');

    $this->travelTo(Appointments::at('2026-11-10 08:59:59.999999'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'room', $subject))->toBe(0);

    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    $this->artisan('assistant:cues')->assertSuccessful();
    $this->artisan('assistant:cues')->assertSuccessful();

    expect(schedulerJobs($company, 'room', $subject))->toBe(1)
        ->and(takeScheduled($company, $subject))->toBe([$revisit['cue_id']]);
});

it('plánovač probudí zralý timer a zachrání event bez jobu, okamžitý job neopakuje', function () {
    [$company, $other] = Companies::two();
    $this->travelTo(Appointments::at('2026-11-09 06:59'));
    $timerRoom = (string) Str::uuid7();
    $eventRoom = (string) Str::uuid7();
    $immediateRoom = (string) Str::uuid7();
    $timer = schedulerCue($company, $timerRoom, CueKind::Timer, '2026-11-09 07:01');
    // Stejně jako u události s posunutými hodinami čeká plánovač jen u dávky.
    $event = schedulerCue($other, $eventRoom, CueKind::Event, '2026-11-09 07:05');
    $immediate = schedulerCue($company, $immediateRoom, CueKind::Event, '2026-11-09 07:00');
    CompanyActions::run($company, new WakeCue($immediate['cue_id'], immediate: true));
    expect($timer['wake'])->toBeFalse()->and($event['wake'])->toBeTrue();

    expect(fn () => CompanyActions::run($company, new WakeCue($event['cue_id'])))->toThrow(ModelNotFoundException::class);
    // Funkce běží mimo firmu: smí vrátit jen tyhle dva sloupce.
    $due = DB::select('select * from assistant_cues_due(?, ?::text[], ?, ?, ?)', [now(), '{event}', now()->subHour(), now()->subDay(), 100]);
    expect($due)->toHaveCount(1)
        ->and((array) $due[0])->toBe(['company_id' => $other->id, 'id' => $event['cue_id']]);

    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'room', $timerRoom))->toBe(0)
        ->and(schedulerJobs($other, 'room', $eventRoom))->toBe(1)
        ->and(schedulerJobs($company, 'room', $immediateRoom))->toBe(1);

    $this->travelTo(Appointments::at('2026-11-09 07:01'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'room', $timerRoom))->toBe(1)
        ->and(takeScheduled($company, $timerRoom))->toBe([$timer['cue_id']]);
});

it('dávku bez další události probudí plánovač jednou až v jejím due_at', function () {
    $company = Companies::create('Hájek podlahy');
    $subject = (string) Str::uuid7();
    config(['assistant.cues.subject_daily_turns' => 1]);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    schedulerCue($company, $subject, CueKind::Event, '2026-11-09 10:00');
    takeScheduled($company, $subject);

    $batch = array_map(fn () => schedulerCue($company, $subject, CueKind::Event, '2026-11-09 10:00'), range(1, 3));
    expect(array_column($batch, 'wake'))->toBe([false, false, false]);

    $this->travelTo(Appointments::at('2026-11-09 10:29'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'room', $subject))->toBe(0);

    $this->travelTo(Appointments::at('2026-11-09 10:30'));
    $this->artisan('assistant:cues')->assertSuccessful();
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'room', $subject))->toBe(1)
        ->and(takeScheduled($company, $subject))->toEqualCanonicalizing(array_column($batch, 'cue_id'));
});

it('dávku, která dozraje v noci, převezme ráno jeden tah nového dne a další událost může vzbudit nový tah', function () {
    $company = Companies::create('Hájek podlahy');
    $subject = (string) Str::uuid7();
    $this->travelTo(Appointments::at('2026-11-09 21:50'));
    foreach (range(1, 20) as $ignored) {
        schedulerCue($company, $subject, CueKind::Event, '2026-11-09 21:50');
        takeScheduled($company, $subject);
    }
    $batch = array_map(fn () => schedulerCue($company, $subject, CueKind::Event, '2026-11-09 21:50'), range(1, 21));
    expect(array_column($batch, 'wake'))->toBe(array_fill(0, 21, false));

    foreach (['2026-11-09 22:20', '2026-11-10 05:59'] as $night) {
        $this->travelTo(Appointments::at($night));
        $this->artisan('assistant:cues')->assertSuccessful();
        expect(schedulerJobs($company, 'room', $subject))->toBe(0);
    }

    $this->travelTo(Appointments::at('2026-11-10 06:00'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'room', $subject))->toBe(1)
        ->and(takeScheduled($company, $subject))->toEqualCanonicalizing(array_column($batch, 'cue_id'));
    $thought = CompanyContext::run($company->id, fn () => AssistantCue::ofSubject('room', $subject)->where('local_date', '2026-11-10')->get());
    expect($thought->pluck('turn_id')->unique()->count())->toBe(1)
        ->and($thought->count())->toBe(21)
        ->and(schedulerCue($company, $subject, CueKind::Event, '2026-11-10 06:00')['wake'])->toBeTrue();
});

it('plánovač znovu použije porady podle času firmy a vynechá den pracovního klidu', function () {
    $company = Companies::create('Hájek podlahy');
    $refs = fn () => CompanyContext::run($company->id, fn () => AssistantCue::query()->where('kind', CueKind::Clock)->orderBy('due_at')->pluck('source_ref')->all());
    $this->travelTo(Appointments::at('2026-11-08 19:00'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect($refs())->toBe([]);

    $this->travelTo(Appointments::at('2026-11-09 06:59'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect($refs())->toBe([])
        ->and(schedulerJobs($company, 'company', $company->id))->toBe(0);

    $this->travelTo(Appointments::at('2026-11-09 07:00:15'));
    $this->artisan('assistant:cues')->assertSuccessful();
    $this->artisan('assistant:cues')->assertSuccessful();
    expect($refs())->toBe(['briefing:morning:2026-11-09'])
        ->and(schedulerJobs($company, 'company', $company->id))->toBe(1);

    $this->travelTo(Appointments::at('2026-11-09 18:00'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'company', $company->id))->toBe(2)
        ->and($refs())->toHaveCount(2);

    $job = Queue::pushed(RunAssistantTurn::class)->first();
    FakeModel::swap([ReplyTurns::silent()]);
    $job->handle(app(AssistantTurns::class));
    expect(schedulerJobs($company, 'company', $company->id))->toBe(2);

    // 17. 11. je svátek v úterý: pracovní den podle týdne, ale porada se nekoná.
    $this->travelTo(Appointments::at('2026-11-17 07:00'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect($refs())->toHaveCount(2)
        ->and(schedulerJobs($company, 'company', $company->id))->toBe(2);
});

it('„Ozvi se v šest“ (dohoda briefing_time): ranní porada v 6:00, ne v 7:00', function () {
    $company = Companies::create('Hájek podlahy');
    $this->travelTo(Appointments::at('2026-11-08 19:00'));
    Rules::agree($company, 'briefing_time', 'company', null, 'Ozvi se v šest.', ['morning' => '06:00', 'evening' => '18:00']);
    $cues = fn () => CompanyContext::run($company->id, fn () => AssistantCue::query()->where('kind', CueKind::Clock)->get(['source_ref', 'due_at'])
        ->map(fn (AssistantCue $cue) => [$cue->source_ref, $cue->due_at->equalTo(Appointments::at('2026-11-09 06:00'))])->all());

    $this->travelTo(Appointments::at('2026-11-09 05:59'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect($cues())->toBe([]);

    $this->travelTo(Appointments::at('2026-11-09 06:00'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect($cues())->toBe([['briefing:morning:2026-11-09', true]])
        ->and(schedulerJobs($company, 'company', $company->id))->toBe(1);
});

it('porada, do které se slučují podněty, má čas z dohody: ranní 6:00, večerní 19:30', function () {
    $company = Companies::create('Hájek podlahy');
    $this->travelTo(Appointments::at('2026-11-08 19:00'));
    Rules::agree($company, 'briefing_time', 'company', null, 'Ozvi se v šest.', ['morning' => '06:00', 'evening' => '19:30']);

    [$morning, $evening] = CompanyContext::run($company->id, fn () => [
        app(Briefings::class)->morning(now()->toImmutable()), app(Briefings::class)->evening(now()->toImmutable()),
    ]);

    expect(CarbonImmutable::parse($morning->dueAt)->equalTo(Appointments::at('2026-11-09 06:00')))->toBeTrue()
        ->and(CarbonImmutable::parse($evening->dueAt)->equalTo(Appointments::at('2026-11-09 19:30')))->toBeTrue();
});

it('poradu dožene jen do dvou hodin po jejím čase, později ne', function () {
    $company = Companies::create('Hájek podlahy');
    $refs = fn () => CompanyContext::run($company->id, fn () => AssistantCue::query()->where('kind', CueKind::Clock)->orderBy('due_at')->pluck('source_ref')->all());

    $this->travelTo(Appointments::at('2026-11-09 09:00'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect($refs())->toBe(['briefing:morning:2026-11-09'])
        ->and(schedulerJobs($company, 'company', $company->id))->toBe(1);

    $this->travelTo(Appointments::at('2026-11-10 09:00:01'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect($refs())->toBe(['briefing:morning:2026-11-09']);

    $this->travelTo(Appointments::at('2026-11-10 20:00'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect($refs())->toBe(['briefing:morning:2026-11-09', 'briefing:evening:2026-11-10']);

    $this->travelTo(Appointments::at('2026-11-11 20:00:01'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect($refs())->toHaveCount(2);
});

it('firma založená ve 23:30 dnešní poradu nedostane', function () {
    $this->travelTo(Appointments::at('2026-11-09 23:30'));
    $company = Companies::create('Hájek podlahy');

    $this->artisan('assistant:cues')->assertSuccessful();

    expect(CompanyContext::run($company->id, fn () => AssistantCue::query()->where('kind', CueKind::Clock)->count()))->toBe(0)
        ->and(schedulerJobs($company, 'company', $company->id))->toBe(0);
});

it('porada se sloučenými podněty se probudí i po toleranci', function () {
    $company = Companies::create('Hájek podlahy');
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    config(['assistant.cues.company_daily_turns' => 0]);
    $timer = schedulerCue($company, (string) Str::uuid7(), CueKind::Timer, '2026-11-09 10:00');
    $this->artisan('assistant:cues')->assertSuccessful();
    $evening = CompanyContext::run($company->id, fn () => AssistantCue::query()->findOrFail($timer['cue_id'])->merged_into);
    expect($evening)->not->toBeNull()
        ->and(schedulerJobs($company, 'company', $company->id))->toBe(0);

    $this->travelTo(Appointments::at('2026-11-09 21:00'));
    $this->artisan('assistant:cues')->assertSuccessful();

    expect(schedulerJobs($company, 'company', $company->id))->toBe(1)
        ->and(CompanyContext::run($company->id, fn () => AssistantCue::query()->findOrFail($evening)->status))->toBe(CueStatus::Pending);
});

it('prázdná porada bez značky se po toleranci zahodí a nikoho nevzbudí', function () {
    $company = Companies::create('Hájek podlahy');
    $this->travelTo(Appointments::at('2026-11-09 06:00'));
    $record = CompanyContext::run($company->id, fn () => app(Briefings::class)->morning(now()->toImmutable()));
    $briefing = CompanyActions::run($company, $record)->data['cue_id'];

    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->artisan('assistant:cues')->assertSuccessful();

    $cue = CompanyContext::run($company->id, fn () => AssistantCue::query()->findOrFail($briefing));
    expect($cue->status)->toBe(CueStatus::Dropped)
        ->and($cue->drop_reason)->toBe(CueDropReason::BriefingMissed)
        ->and(schedulerJobs($company, 'company', $company->id))->toBe(0)
        ->and(CompanyActions::events($company, 'assistant.cue_updated')[0]['payload']['guard'])->toBe('missed_briefing');
});

it('prázdnou poradu po ztraceném jobu budí jen do dvou hodin, pak ji zahodí', function () {
    $company = Companies::create('Hájek podlahy');
    $this->travelTo(Appointments::at('2026-11-09 07:00'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'company', $company->id))->toBe(1);

    $this->travelTo(Appointments::at('2026-11-09 09:00'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'company', $company->id))->toBe(2);

    $this->travelTo(Appointments::at('2026-11-09 09:15:01'));
    $this->artisan('assistant:cues')->assertSuccessful();
    $this->travelTo(Appointments::at('2026-11-09 09:31'));
    $this->artisan('assistant:cues')->assertSuccessful();

    $cue = CompanyContext::run($company->id, fn () => AssistantCue::query()->where('kind', CueKind::Clock)->sole());
    expect($cue->status)->toBe(CueStatus::Dropped)
        ->and($cue->drop_reason)->toBe(CueDropReason::BriefingMissed)
        ->and(schedulerJobs($company, 'company', $company->id))->toBe(2);
});

it('firma s prázdným týdnem poradu od plánovače nedostane', function () {
    $company = Companies::create('Hájek podlahy');
    $this->travelTo(Appointments::at('2026-11-09 07:00'));
    CompanyActions::run($company, new SetCalendarSettings([], Appointments::SURVEY_MINUTES, null));

    $this->artisan('assistant:cues')->assertSuccessful();

    expect(CompanyContext::run($company->id, fn () => AssistantCue::query()->where('kind', CueKind::Clock)->count()))->toBe(0);
});

it('podnět, jehož job vypršel, se probudí znovu právě jednou; příliš starý už ne', function () {
    $company = Companies::create('Hájek podlahy');
    $subject = (string) Str::uuid7();
    $this->travelTo(Appointments::at('2026-11-09 09:00'));
    $revisit = schedulerCue($company, $subject, CueKind::Revisit, '2026-11-09 09:00');

    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'room', $subject))->toBe(1);

    // Job ještě žije: značka platí, druhý job nevznikne.
    $this->travelTo(Appointments::at('2026-11-09 09:14:59'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'room', $subject))->toBe(1);

    $this->travelTo(Appointments::at('2026-11-09 09:15'));
    $this->artisan('assistant:cues')->assertSuccessful();
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'room', $subject))->toBe(2);

    $this->travelTo(Appointments::at('2026-11-10 08:59'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'room', $subject))->toBe(3);

    // Značka zase vypršela, ale podnět je přes hranici stáří.
    $this->travelTo(Appointments::at('2026-11-10 09:15'));
    $this->artisan('assistant:cues')->assertSuccessful();
    $cue = CompanyContext::run($company->id, fn () => AssistantCue::query()->findOrFail($revisit['cue_id']));
    expect(schedulerJobs($company, 'room', $subject))->toBe(3)
        ->and($cue->status)->toBe(CueStatus::Pending)
        ->and(AssistantCue::dueForWake(now(), 100))->toBe([]);
});

it('převzatý podnět se po vypršení jobu znovu nebudí', function () {
    $company = Companies::create('Hájek podlahy');
    $subject = (string) Str::uuid7();
    $this->travelTo(Appointments::at('2026-11-09 09:00'));
    schedulerCue($company, $subject, CueKind::Revisit, '2026-11-09 09:00');
    $this->artisan('assistant:cues')->assertSuccessful();
    takeScheduled($company, $subject);

    $this->travelTo(Appointments::at('2026-11-09 09:30'));
    $this->artisan('assistant:cues')->assertSuccessful();

    expect(schedulerJobs($company, 'room', $subject))->toBe(1);
});

it('stráž se uplatní i před jobem plánovače', function () {
    $company = Companies::create('Hájek podlahy');
    $subject = (string) Str::uuid7();
    $this->travelTo(Appointments::at('2026-11-09 09:00'));
    $timer = schedulerCue($company, $subject, CueKind::Timer, '2026-11-09 09:00');
    config(['assistant.cues.company_daily_turns' => 0]);

    $this->artisan('assistant:cues')->assertSuccessful();

    $cue = CompanyContext::run($company->id, fn () => AssistantCue::query()->findOrFail($timer['cue_id']));
    expect(schedulerJobs($company, 'room', $subject))->toBe(0)
        ->and($cue->status)->toBe(CueStatus::Merged)
        ->and($cue->merged_into)->not->toBeNull();
});
