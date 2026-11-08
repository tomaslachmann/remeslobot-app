<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\WakeCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;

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
    $due = DB::select('select * from assistant_cues_due(?, ?)', [now(), 100]);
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

it('dávku přes půlnoc převezme jeden tah nového dne a další událost může vzbudit nový tah', function () {
    $company = Companies::create('Hájek podlahy');
    $subject = (string) Str::uuid7();
    $this->travelTo(Appointments::at('2026-11-09 23:50'));
    foreach (range(1, 20) as $ignored) {
        schedulerCue($company, $subject, CueKind::Event, '2026-11-09 23:50');
        takeScheduled($company, $subject);
    }
    $batch = array_map(fn () => schedulerCue($company, $subject, CueKind::Event, '2026-11-09 23:50'), range(1, 21));
    expect(array_column($batch, 'wake'))->toBe(array_fill(0, 21, false));

    $this->travelTo(Appointments::at('2026-11-10 00:19'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'room', $subject))->toBe(0);

    $this->travelTo(Appointments::at('2026-11-10 00:20'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'room', $subject))->toBe(1)
        ->and(takeScheduled($company, $subject))->toEqualCanonicalizing(array_column($batch, 'cue_id'));
    $thought = CompanyContext::run($company->id, fn () => AssistantCue::ofSubject('room', $subject)->where('local_date', '2026-11-10')->get());
    expect($thought->pluck('turn_id')->unique()->count())->toBe(1)
        ->and($thought->count())->toBe(21)
        ->and(schedulerCue($company, $subject, CueKind::Event, '2026-11-10 00:20')['wake'])->toBeTrue();
});

it('plánovač znovu použije porady podle času firmy a vynechá den pracovního klidu', function () {
    $company = Companies::create('Hájek podlahy');
    $refs = fn () => CompanyContext::run($company->id, fn () => AssistantCue::query()->where('kind', CueKind::Clock)->orderBy('due_at')->pluck('source_ref')->all());
    $this->travelTo(Appointments::at('2026-11-08 19:00'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect($refs())->toBe([]);

    $this->travelTo(Appointments::at('2026-11-09 06:59'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect($refs())->toBe(['briefing:morning:2026-11-09', 'briefing:evening:2026-11-09'])
        ->and(schedulerJobs($company, 'company', $company->id))->toBe(0);

    $this->travelTo(Appointments::at('2026-11-09 07:00:15'));
    $this->artisan('assistant:cues')->assertSuccessful();
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'company', $company->id))->toBe(1);

    $this->travelTo(Appointments::at('2026-11-09 18:00'));
    $this->artisan('assistant:cues')->assertSuccessful();
    expect(schedulerJobs($company, 'company', $company->id))->toBe(2)
        ->and($refs())->toHaveCount(2);

    $job = Queue::pushed(RunAssistantTurn::class)->first();
    $job->handle(app(AssistantTurns::class));
    expect(schedulerJobs($company, 'company', $company->id))->toBe(2);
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
