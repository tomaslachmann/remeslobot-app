<?php

use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuards;
use App\Domain\Assistant\Subjects\Job\OpenJobDocuments;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Subscriptions;

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    $this->cap = new class implements SpendingCap
    {
        public SpendingCapState $state = SpendingCapState::Below;

        public function state(string $companyId): SpendingCapState
        {
            return $this->state;
        }
    };
    app()->instance(SpendingCap::class, $this->cap);
});

function capCue(Company $company, string $subjectType, string $subjectId, CueKind $kind = CueKind::Event): array
{
    return CompanyActions::run($company, new RecordCue($subjectType, $subjectId, $kind, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())))->data;
}

function loadCapCue(Company $company, string $id): AssistantCue
{
    return CompanyContext::run($company->id, fn () => AssistantCue::query()->findOrFail($id));
}

function capTake(Company $company, string $subjectType, string $subjectId): array
{
    return CompanyActions::run($company, new TakeCues($subjectType, $subjectId, (string) Str::uuid7()))->data['cue_ids'];
}

function capBriefing(Company $company, bool $morning): RecordCue
{
    return CompanyContext::run($company->id, fn () => $morning
        ? app(Briefings::class)->morning(now()->toImmutable())
        : app(Briefings::class)->evening(now()->toImmutable()));
}

function closedCueJob(Company $company, JobStatus $status = JobStatus::Lost, ?CloseReason $reason = CloseReason::Price, string $phone = '777123456'): string
{
    $person = People::create($company, 'Jan Novák', $phone);

    return Jobs::asTradesman($company, new CreateJob($person, 'Koupelna', status: $status, closeReason: $reason))->data['job_id'];
}

/** Přetečený podnět nad nulovým stropem firmy: kam se sloučí, ukazuje volba porady. */
function overflowBriefing(Company $company): AssistantCue
{
    config(['assistant.cues.company_daily_turns' => 0]);

    return mergedBriefing($company, capCue($company, 'room', (string) Str::uuid7())['cue_id']);
}

function mergedBriefing(Company $company, string $id): AssistantCue
{
    $cue = loadCapCue($company, $id);
    expect($cue->status)->toBe(CueStatus::Merged)->and($cue->merged_into)->not->toBeNull();

    $briefing = loadCapCue($company, $cue->merged_into);
    expect($briefing->kind)->toBe(CueKind::Clock)
        ->and($briefing->subject_type)->toBe('company')
        ->and($briefing->subject_id)->toBe($company->id);

    return $briefing;
}

function reduceCompany(Company $company): void
{
    Subscriptions::payments();
    CompanyActions::run($company, SwitchReducedMode::enter(TrialEndReason::NAME));
}

/** Podněty, které už tah vzal: započtené do stropů dne. Bez místnosti každý nad jiným subjektem. */
function thoughtCues(Company $company, int $count, ?string $room = null): void
{
    foreach (range(1, $count) as $_) {
        CompanyActions::run($company, new InsertRow('assistant_cues', [
            'id' => (string) Str::uuid7(), 'company_id' => $company->id,
            'subject_type' => 'room', 'subject_id' => $room ?? (string) Str::uuid7(), 'kind' => 'event',
            'source_ref' => (string) Str::uuid7(), 'due_at' => now(), 'status' => 'thought',
            'turn_id' => (string) Str::uuid7(), 'local_date' => '2026-11-09',
        ]));
    }
}

/** @return list<string|null> stráže z událostí změny podnětu, v pořadí zápisu */
function cueUpdateGuards(Company $company): array
{
    return array_map(fn (array $event) => $event['payload']['guard'], CompanyActions::events($company, 'assistant.cue_updated'));
}

/*
| Situace | Výsledek |
|---|---|
| 201. podnět ve firmě za den | sloučí se do večerní porady (`merged_into` = podnět `clock` večer) |
| firma nad tvrdým stropem útraty | podněty `event`, `timer`, `revisit` `merged_into` ranní porady |
| firma nad měkkým stropem útraty (#1137) | jen `event` s `due_at` = teď + 30 min, večerní porada `merged_into` ranní, ranní se vezme v 7:00 |
| zakázka `lost` bez otevřených dokladů dostane událost | podnět `dropped` s důvodem `subject_closed` |
*/

test('201. podnět ve firmě za den', function () {
    thoughtCues($this->company, 199);

    $last = capCue($this->company, 'room', (string) Str::uuid7());
    expect($last['wake'])->toBeTrue();

    $overflow = capCue($this->company, 'room', (string) Str::uuid7());
    expect($overflow['wake'])->toBeFalse();

    $briefing = mergedBriefing($this->company, $overflow['cue_id']);
    expect($briefing->source_ref)->toBe('briefing:evening:2026-11-09')
        ->and($briefing->due_at->equalTo(Appointments::at('2026-11-09 18:00')))->toBeTrue();

    $another = capCue($this->company, 'room', (string) Str::uuid7());
    expect(mergedBriefing($this->company, $another['cue_id'])->id)->toBe($briefing->id);
    expect(capCue(Companies::create('Novák instalace'), 'room', (string) Str::uuid7())['wake'])->toBeTrue();
});

test('firma nad tvrdým stropem útraty', function () {
    $this->cap->state = SpendingCapState::Hard;
    $room = (string) Str::uuid7();
    $event = capCue($this->company, 'room', $room);
    $timer = capCue($this->company, 'room', $room, CueKind::Timer);
    $revisit = capCue($this->company, 'room', $room, CueKind::Revisit);

    expect($event['wake'])->toBeFalse()
        ->and(capTake($this->company, 'room', $room))->toBe([]);

    $briefing = mergedBriefing($this->company, $event['cue_id']);
    expect($briefing->source_ref)->toBe('briefing:morning:2026-11-10')
        ->and($briefing->due_at->equalTo(Appointments::at('2026-11-10 07:00')))->toBeTrue()
        ->and(mergedBriefing($this->company, $timer['cue_id'])->id)->toBe($briefing->id)
        ->and(mergedBriefing($this->company, $revisit['cue_id'])->id)->toBe($briefing->id);

    $evening = CompanyActions::run($this->company, capBriefing($this->company, morning: false))->data;
    $this->travelTo(Appointments::at('2026-11-09 18:00'));
    expect(capTake($this->company, 'company', $this->company->id))->toBe([])
        ->and(mergedBriefing($this->company, $evening['cue_id'])->id)->toBe($briefing->id);

    $this->travelTo(Appointments::at('2026-11-10 07:00'));
    expect(capTake($this->company, 'company', $this->company->id))->toBe([$briefing->id]);
});

test('zakázka `lost` bez otevřených dokladů dostane událost', function () {
    $job = closedCueJob($this->company);
    $result = capCue($this->company, 'job', $job);
    $cue = loadCapCue($this->company, $result['cue_id']);

    expect($result['wake'])->toBeFalse()
        ->and($cue->status)->toBe(CueStatus::Dropped)
        ->and($cue->drop_reason)->toBe(CueDropReason::SubjectClosed)
        ->and(CompanyActions::events($this->company, 'assistant.cue_updated')[0]['payload']['drop_reason'])->toBe('subject_closed')
        ->and(cueUpdateGuards($this->company))->toBe(['closed_subject']);
});

test('zakázku s otevřeným dokladem stráž nezahodí', function () {
    app()->instance(OpenJobDocuments::class, new class implements OpenJobDocuments
    {
        public function existFor(string $jobId): bool
        {
            return true;
        }
    });
    app()->forgetInstance(TurnSubjects::class);
    app()->forgetInstance(CueGuards::class);
    $job = closedCueJob($this->company);
    expect(capCue($this->company, 'job', $job)['wake'])->toBeTrue();
});

test('úsporný režim zahodí podnět i při změně až po odeslání jobu', function () {
    $room = (string) Str::uuid7();
    $first = capCue($this->company, 'room', $room);
    expect($first['wake'])->toBeTrue();

    reduceCompany($this->company);
    $second = capCue($this->company, 'room', $room);

    expect($second['wake'])->toBeFalse()
        ->and(capTake($this->company, 'room', $room))->toBe([]);
    foreach ([$first, $second] as $result) {
        expect(loadCapCue($this->company, $result['cue_id'])->drop_reason)->toBe(CueDropReason::ReducedMode);
    }
    expect(cueUpdateGuards($this->company))->toBe(['reduced_mode', 'reduced_mode']);
});

test('měkký strop seskupí události na 30 minut; večerní porada neběží a sloučí se do ranní, ranní běží', function () {
    $this->cap->state = SpendingCapState::Soft;
    $room = (string) Str::uuid7();
    $first = capCue($this->company, 'room', $room);
    $dueAt = now()->addMinutes(30);
    $this->travelTo(now()->addMinutes(10));
    $second = capCue($this->company, 'room', $room);
    $evening = CompanyActions::run($this->company, capBriefing($this->company, morning: false))->data;

    expect($first['wake'])->toBeFalse()
        ->and($second['wake'])->toBeFalse()
        ->and(loadCapCue($this->company, $first['cue_id'])->due_at->equalTo($dueAt))->toBeTrue()
        ->and(loadCapCue($this->company, $second['cue_id'])->due_at->equalTo($dueAt))->toBeTrue()
        ->and(capTake($this->company, 'room', $room))->toBe([]);
    $this->travelTo($dueAt);
    expect(capTake($this->company, 'room', $room))->toEqualCanonicalizing([$first['cue_id'], $second['cue_id']]);

    $this->travelTo(Appointments::at('2026-11-09 18:00'));
    expect(capTake($this->company, 'company', $this->company->id))->toBe([]);
    $morning = mergedBriefing($this->company, $evening['cue_id']);
    expect($morning->source_ref)->toBe('briefing:morning:2026-11-10')
        ->and(cueUpdateGuards($this->company))->toContain('evening_briefing');
    $this->travelTo(Appointments::at('2026-11-09 20:00'));
    expect(capTake($this->company, 'company', $this->company->id))->toBe([]);

    // Dávka stropu je jen pro podněty `event`: ranní porada běží v čase, ne v 7:30.
    $this->travelTo(Appointments::at('2026-11-10 07:00'));
    expect(capTake($this->company, 'company', $this->company->id))->toBe([$morning->id]);
});

test('měkký strop odkládá dávkou jen podněty `event`, budík a návrat běží hned', function () {
    $this->cap->state = SpendingCapState::Soft;
    $room = (string) Str::uuid7();
    $event = capCue($this->company, 'room', $room);
    [$timerRoom, $revisitRoom] = [(string) Str::uuid7(), (string) Str::uuid7()];
    $timer = capCue($this->company, 'room', $timerRoom, CueKind::Timer);
    $revisit = capCue($this->company, 'room', $revisitRoom, CueKind::Revisit);

    expect($event['wake'])->toBeFalse()
        ->and(loadCapCue($this->company, $event['cue_id'])->batched_at)->not->toBeNull()
        ->and(cueUpdateGuards($this->company))->toBe(['soft_cap_batch'])
        ->and(capTake($this->company, 'room', $room))->toBe([])
        ->and(capTake($this->company, 'room', $timerRoom))->toBe([$timer['cue_id']])
        ->and(capTake($this->company, 'room', $revisitRoom))->toBe([$revisit['cue_id']]);
});

test('pod měkkým stropem večerní porada běží v čase', function () {
    $evening = CompanyActions::run($this->company, capBriefing($this->company, morning: false))->data;

    $this->travelTo(Appointments::at('2026-11-09 18:00'));
    expect(capTake($this->company, 'company', $this->company->id))->toBe([$evening['cue_id']]);
});

test('po čase večerní porady v pátek se použije porada dalšího pracovního dne', function () {
    config(['assistant.cues.company_daily_turns' => 0]);
    $this->travelTo(Appointments::at('2026-11-13 18:01'));
    $result = capCue($this->company, 'room', (string) Str::uuid7());

    $briefing = mergedBriefing($this->company, $result['cue_id']);
    expect($briefing->source_ref)->toBe('briefing:evening:2026-11-16')
        ->and($briefing->due_at->equalTo(Appointments::at('2026-11-16 18:00')))->toBeTrue();
});

test('úsporný režim z tvrdého stropu sloučí podněty do ranní porady a ta se vezme', function () {
    $this->cap->state = SpendingCapState::Hard;
    reduceCompany($this->company);

    $event = capCue($this->company, 'room', (string) Str::uuid7());
    $briefing = mergedBriefing($this->company, $event['cue_id']);
    expect($event['wake'])->toBeFalse()
        ->and($briefing->source_ref)->toBe('briefing:morning:2026-11-10');

    $this->travelTo(Appointments::at('2026-11-10 07:00'));
    expect(capTake($this->company, 'company', $this->company->id))->toBe([$briefing->id]);
});

test('úsporný režim bez tvrdého stropu zahodí podnět i ranní poradu', function () {
    $morning = CompanyActions::run($this->company, capBriefing($this->company, morning: true))->data;
    reduceCompany($this->company);

    $event = capCue($this->company, 'room', (string) Str::uuid7());
    $this->travelTo(Appointments::at('2026-11-10 07:00'));

    expect($event['wake'])->toBeFalse()
        ->and(capTake($this->company, 'company', $this->company->id))->toBe([]);
    foreach ([$event, $morning] as $result) {
        expect(loadCapCue($this->company, $result['cue_id'])->drop_reason)->toBe(CueDropReason::ReducedMode);
    }
    expect(cueUpdateGuards($this->company))->toBe(['reduced_mode', 'reduced_mode']);
});

test('úsporný režim nad měkkým stropem podnět zahodí, neodloží', function () {
    $this->cap->state = SpendingCapState::Soft;
    reduceCompany($this->company);

    $result = capCue($this->company, 'room', (string) Str::uuid7());
    $cue = loadCapCue($this->company, $result['cue_id']);

    expect($result['wake'])->toBeFalse()
        ->and($cue->status)->toBe(CueStatus::Dropped)
        ->and($cue->drop_reason)->toBe(CueDropReason::ReducedMode)
        ->and(cueUpdateGuards($this->company))->toBe(['reduced_mode']);
});

test('pořadí stráží: uzavřená zakázka v úsporném režimu má důvod `subject_closed`', function () {
    $job = closedCueJob($this->company);
    reduceCompany($this->company);

    $cue = loadCapCue($this->company, capCue($this->company, 'job', $job)['cue_id']);

    expect($cue->drop_reason)->toBe(CueDropReason::SubjectClosed)
        ->and(cueUpdateGuards($this->company))->toBe(['closed_subject']);
});

test('pořadí stráží: nad tvrdým stropem i nad stropem firmy jde podnět do ranní porady', function () {
    $this->cap->state = SpendingCapState::Hard;

    expect(overflowBriefing($this->company)->source_ref)->toBe('briefing:morning:2026-11-10')
        ->and(cueUpdateGuards($this->company))->toBe(['spending_cap']);
});

test('pořadí stráží: prázdná večerní porada po toleranci nad tvrdým stropem propadne a ranní nezaloží', function () {
    $evening = CompanyActions::run($this->company, capBriefing($this->company, false))->data['cue_id'];
    $this->cap->state = SpendingCapState::Hard;
    $this->travelTo(Appointments::at('2026-11-09 20:00:01'));

    expect(capTake($this->company, 'company', $this->company->id))->toBe([])
        ->and(loadCapCue($this->company, $evening)->drop_reason)->toBe(CueDropReason::BriefingMissed)
        ->and(cueUpdateGuards($this->company))->toBe(['missed_briefing'])
        ->and(CompanyContext::run($this->company->id, fn () => AssistantCue::query()->where('kind', CueKind::Clock)->count()))->toBe(1);
});

test('pořadí stráží: subjekt nad 20 ve firmě nad 200 se sloučí do večerní porady', function () {
    $room = (string) Str::uuid7();
    thoughtCues($this->company, 20, $room);
    thoughtCues($this->company, 180);

    $briefing = mergedBriefing($this->company, capCue($this->company, 'room', $room)['cue_id']);

    expect($briefing->source_ref)->toBe('briefing:evening:2026-11-09')
        ->and(cueUpdateGuards($this->company))->toBe(['company_daily_cap']);
});

test('dokončená zakázka bez dokladů se nezahodí, zrušená ano', function () {
    $completed = closedCueJob($this->company, JobStatus::Completed, null);
    $cancelled = closedCueJob($this->company, JobStatus::Cancelled, CloseReason::CustomerCancelled, '777123457');

    expect(capCue($this->company, 'job', $completed)['wake'])->toBeTrue();

    $dropped = capCue($this->company, 'job', $cancelled);
    expect($dropped['wake'])->toBeFalse()
        ->and(loadCapCue($this->company, $dropped['cue_id'])->drop_reason)->toBe(CueDropReason::SubjectClosed);
});

test('událost sloučení říká, do které porady podnět šel', function () {
    $briefing = overflowBriefing($this->company);
    $updates = CompanyActions::events($this->company, 'assistant.cue_updated');

    expect($updates)->toHaveCount(1)
        ->and($updates[0]['payload']['status'])->toBe('merged')
        ->and($updates[0]['payload']['merged_into'])->toBe($briefing->id);
});

test('firma s prázdným týdnem vezme poradu nejbližšího kalendářního dne a nezastaví se', function () {
    CompanyActions::run($this->company, new SetCalendarSettings([], Appointments::SURVEY_MINUTES, null));
    $this->travelTo(Appointments::at('2026-11-13 18:01'));

    $briefing = overflowBriefing($this->company);
    expect($briefing->source_ref)->toBe('briefing:evening:2026-11-14')
        ->and($briefing->due_at->equalTo(Appointments::at('2026-11-14 18:00')))->toBeTrue();
});

test('v sobotu se použije porada dalšího pracovního dne', function () {
    $this->travelTo(Appointments::at('2026-11-14 10:00'));

    expect(overflowBriefing($this->company)->source_ref)->toBe('briefing:evening:2026-11-16');
});

test('svátek se při volbě porady přeskočí, i když je to dnešek', function () {
    $this->travelTo(Appointments::at('2026-11-16 18:01'));
    expect(overflowBriefing($this->company)->source_ref)->toBe('briefing:evening:2026-11-18');

    $this->travelTo(Appointments::at('2026-11-17 10:00'));
    expect(overflowBriefing($this->company)->source_ref)->toBe('briefing:evening:2026-11-18');
});

test('přesně v čase porady se ještě sloučí do ní, zpracovaná porada se přeskočí', function () {
    $this->travelTo(Appointments::at('2026-11-09 18:00'));
    $evening = overflowBriefing($this->company);
    expect($evening->source_ref)->toBe('briefing:evening:2026-11-09')
        ->and(capTake($this->company, 'company', $this->company->id))->toBe([$evening->id]);

    expect(overflowBriefing($this->company)->source_ref)->toBe('briefing:evening:2026-11-10');
});

test('zápis a převzetí podnětu drží stejný firemní zámek až do commitu', function () {
    $company = $this->company;
    $other = Companies::create('Novák instalace');
    $room = (string) Str::uuid7();
    $competingConnectionCanLock = fn (Company $firm): bool => DB::connection(Connections::OWNER)->selectOne(
        'select pg_try_advisory_xact_lock(hashtextextended(?, 0)) as acquired',
        [TransactionLock::key('assistant_cue_admission', $firm->id)],
    )->acquired;

    DB::transaction(function () use ($company, $other, $room, $competingConnectionCanLock) {
        capCue($company, 'room', $room);
        expect($competingConnectionCanLock($company))->toBeFalse()
            ->and($competingConnectionCanLock($other))->toBeTrue();
    });

    expect($competingConnectionCanLock($company))->toBeTrue();

    DB::transaction(function () use ($company, $room, $competingConnectionCanLock) {
        expect(capTake($company, 'room', $room))->toHaveCount(1)
            ->and($competingConnectionCanLock($company))->toBeFalse();
    });

    expect($competingConnectionCanLock($company))->toBeTrue();
});
