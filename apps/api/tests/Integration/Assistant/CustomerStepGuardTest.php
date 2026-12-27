<?php

use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Appointments as DomainAppointments;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuards;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\TurnKey;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Stráž „vlastní krok z tahu zákazníka“ (#1200, zkouška scénáře 11, S11-1): Hlídač nesmí být do 15 s budíkem
 * kroku, který Bára právě udělala v rozhovoru se zákazníkem, jinak položí vedle karty termínu druhou otázku.
 * Podnět se odloží o `assistant.cues.customer_step_minutes` (60) a pak ho vezme tah; časové podněty termínu
 * (`appointment.hold_expiring`) způsobil časovač, ne tah zákazníka, takže budí hned.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | tah zákazníka podrží termín | podněty z jeho událostí jsou `pending` s `due_at` = teď + 60 min, job Hlídače nejde |
 * | uplyne odklad | tah podněty vezme, stráž je podruhé neodloží |
 * | tah zákazníka podrží termín v 5:30, tedy v noci (#2472) | podnět čeká do 6:00 a pak zbytek hodiny, do 6:30 |
 * | do minuty po tahu zákazníka jedná parťák za řemeslníka (bez klíče tahu, s uživatelem) | podnět budí hned |
 * | krok Hlídače nebo tahu řemeslníka (klíč jejich tahu) nad touž místností hned po tahu zákazníka | podnět budí hned |
 * | tah zákazníka podrží termín, pak řemeslník podrží jiný a časovač vyvolá `hold_expiring` | podnět z časovače budí hned |
 * | tah zákazníka podrží čas, který už čeká pro jiného zákazníka (srážka, #352 D3) | podnět ze srážky budí hned |
 * | nabídka parťáka s povolením, pak podržení B parťákem s povolením (srážka, #352 D6); nabídka se blíží konci (`hold_expiring`, D2) | podnět budí hned, ještě před uvolněním |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    Queue::fake([RunAssistantTurn::class]);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    GrantedAreas::install(false);
    // Konzument podnětů začíná od teď: nejdřív běh, pak události tahu.
    HoldTurns::consumers();
});

afterEach(fn () => HoldTurns::repair());

/** @return list<AssistantCue> */
function customerStepCues(Company $company): array
{
    return CompanyContext::run($company->id, fn () => array_values(AssistantCue::query()->orderBy('created_at')->orderBy('id')->get()->all()));
}

/** @return list<string> subjekty jobů myslícího tahu firmy */
function customerStepWatcherJobs(Company $company): array
{
    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->companyId === $company->id)
        ->map(fn (RunAssistantTurn $job) => $job->subjectId)->values()->all();
}

/** Tah zákazníka podrží termín ve čtvrtek 12. 11. a konzumenti doběhnou. */
function customerStepHold(Appointments $scene): void
{
    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-12 09:00'), $scene->jobId));
    HoldTurns::consumers();
}

it('tah zákazníka podrží termín: podněty z jeho událostí počkají hodinu a Hlídač nebudí', function () {
    customerStepHold($this->scene);
    $cues = customerStepCues($this->scene->company);

    expect($cues)->not->toBeEmpty()
        ->and(array_unique(array_map(fn (AssistantCue $cue) => $cue->status, $cues), SORT_REGULAR))->toBe([CueStatus::Pending])
        ->and(array_unique(array_map(fn (AssistantCue $cue) => $cue->due_at->toIso8601String(), $cues)))->toBe([now()->addMinutes(60)->toIso8601String()])
        ->and(array_filter($cues, fn (AssistantCue $cue) => $cue->batched_at === null))->toBe([])
        ->and(customerStepWatcherJobs($this->scene->company))->toBe([]);
});

it('po odkladu tah podněty vezme a stráž je znovu neodloží', function () {
    customerStepHold($this->scene);
    $room = HoldTurns::room($this->scene);
    $count = count(customerStepCues($this->scene->company));

    $this->travelTo(Appointments::at('2026-11-09 11:01'));
    $taken = CompanyActions::run($this->scene->company, new TakeCues('room', $room, (string) Str::uuid7()))->data['cue_ids'];

    expect($taken)->toHaveCount($count)
        ->and(array_unique(array_map(fn (AssistantCue $cue) => $cue->status, customerStepCues($this->scene->company)), SORT_REGULAR))->toBe([CueStatus::Thought]);
});

it('krok z konce noci: ráno podnět dočká zbytek hodiny od svého vzniku', function () {
    $this->travelTo(Appointments::at('2026-11-10 05:30'));
    customerStepHold($this->scene);
    $room = HoldTurns::room($this->scene);
    $ids = array_map(fn (AssistantCue $cue) => $cue->id, customerStepCues($this->scene->company));
    $take = function (string $at) use ($room): array {
        $this->travelTo(Appointments::at($at));

        return CompanyActions::run($this->scene->company, new TakeCues('room', $room, (string) Str::uuid7()))->data['cue_ids'];
    };

    expect($ids)->not->toBeEmpty()
        ->and($take('2026-11-10 06:00'))->toBe([])
        ->and($take('2026-11-10 06:29'))->toBe([])
        ->and($take('2026-11-10 06:31'))->toEqualCanonicalizing($ids);
});

it('časový podnět termínu budí hned, i když z tahu zákazníka čeká odložený podnět', function () {
    customerStepHold($this->scene);
    $room = HoldTurns::room($this->scene);
    $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    Appointments::timers();
    HoldTurns::consumers();

    $expiring = CompanyContext::run($this->scene->company->id, function () {
        $event = app(EventLog::class)->find((int) DB::table('domain_events')->where('type', 'appointment.hold_expiring')->max('seq'));

        return AssistantCue::query()->where('source_ref', $event->id)->firstOrFail();
    });

    expect($expiring->batched_at)->toBeNull()
        ->and($expiring->status)->toBe(CueStatus::Pending)
        ->and(customerStepWatcherJobs($this->scene->company))->toContain($room);
});

/** Podnět z poslední události `$type`. */
function customerStepCueOf(Company $company, string $type): AssistantCue
{
    return CompanyContext::run($company->id, function () use ($type) {
        $event = app(EventLog::class)->find((int) DB::table('domain_events')->where('type', $type)->max('seq'));

        return AssistantCue::query()->where('source_ref', $event->id)->firstOrFail();
    });
}

it('parťák za řemeslníka do minuty po tahu zákazníka: podnět budí hned', function () {
    customerStepHold($this->scene);
    $room = HoldTurns::room($this->scene);
    $this->scene->held($this->scene->assistantFor(), Appointments::slot('2026-11-11 09:00'));
    HoldTurns::consumers();

    expect(customerStepCueOf($this->scene->company, 'appointment.requested')->batched_at)->toBeNull()
        ->and(customerStepWatcherJobs($this->scene->company))->toContain($room);
});

it('krok jiného tahu nad touž místností budí hned, i když tah zákazníka právě doběhl', function (AssistantMode $mode) {
    customerStepHold($this->scene);
    $room = HoldTurns::room($this->scene);
    $turn = Turns::finished($this->scene->company, $mode, $room);
    $actor = $mode === AssistantMode::Watcher ? $this->scene->assistant() : $this->scene->assistantFor();

    $result = app(DomainAppointments::class)->hold($actor, $this->scene->jobId, $this->scene->workerId, AppointmentKind::Survey, [Appointments::slot('2026-11-11 09:00')], TurnKey::call($turn, 1, 0));
    Appointments::ok($result);
    HoldTurns::consumers();

    expect(customerStepCueOf($this->scene->company, 'appointment.requested')->batched_at)->toBeNull()
        ->and(customerStepWatcherJobs($this->scene->company))->toContain($room);
})->with(['Hlídač' => [AssistantMode::Watcher], 'řemeslník' => [AssistantMode::Tradesman]]);

it('vnořený krok Hlídače bez klíče těsně po tahu zákazníka se odloží (záměrný okraj)', function () {
    customerStepHold($this->scene);
    $this->scene->held($this->scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    HoldTurns::consumers();

    expect(customerStepCueOf($this->scene->company, 'appointment.requested')->batched_at)->not->toBeNull();
});

it('nad měkkým stropem se časovač nepřidá k odkladu z tahu zákazníka: čeká jen dávku stropu, ne hodinu', function () {
    customerStepHold($this->scene);
    $room = HoldTurns::room($this->scene);
    $cap = new class implements SpendingCap
    {
        public function state(string $companyId): SpendingCapState
        {
            return SpendingCapState::Soft;
        }
    };
    app()->instance(SpendingCap::class, $cap);
    app()->forgetInstance(CueGuards::class);

    $timer = CompanyActions::run($this->scene->company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'))->data;
    $cue = CompanyContext::run($this->scene->company->id, fn () => AssistantCue::query()->findOrFail($timer['cue_id']));

    expect($cue->due_at->toIso8601String())->toBe(now()->addMinutes(30)->toIso8601String());
});

it('srážka z tahu zákazníka budí hned: řešení navrhne myšlení (#352, D3)', function () {
    $other = $this->scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-12 09:00'));
    HoldTurns::consumers();
    customerStepHold($this->scene);
    $room = HoldTurns::room($this->scene);
    $collision = customerStepCueOf($this->scene->company, 'appointment.requested');

    expect($collision->batched_at)->toBeNull()
        ->and($collision->subject_id)->toBe($room)
        ->and(customerStepWatcherJobs($this->scene->company))->toContain($room);
});

it('nabídka parťáka s povolením a pak podržení B na stejný čas (D6): hold_expiring nabídky probudí myšlení hned, dřív než se uvolní (#352, D2)', function () {
    $other = $this->scene->otherCustomer();
    // Parťák s povolením oblasti nabídne druhému zákazníkovi jiný čas jeho podržení: nabídka čeká na zákazníka.
    $offer = $other->held($other->customer(), Appointments::slot('2026-11-13 09:00'));
    GrantedAreas::install(true);
    Appointments::ok($other->propose(GateCeiling::under($other->assistant(), ProposeAppointmentTime::class, $other->customerId), $offer, Appointments::slot('2026-11-12 09:00')));
    expect(CompanyContext::run($this->scene->company->id, fn () => DB::table('appointments')->where('id', $offer)->value('proposed_by')))->toBe('assistant');
    GrantedAreas::install(true);
    customerStepHold($this->scene);
    $otherRoom = HoldTurns::room($other);
    $requested = CompanyContext::run($this->scene->company->id, fn () => DB::table('domain_events')->where('type', 'appointment.requested')->orderByDesc('seq')->value('payload'));
    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    Appointments::timers();
    HoldTurns::consumers();
    $expiring = CompanyContext::run($this->scene->company->id, fn () => AssistantCue::query()->where('subject_id', $otherRoom)
        ->whereIn('source_ref', DB::table('domain_events')->where('type', 'appointment.hold_expiring')->pluck('id')->all())->get()->all());
    $states = CompanyContext::run($this->scene->company->id, fn () => [
        DB::table('appointments')->where('id', $offer)->value('state'), DB::table('appointments')->where('job_id', $this->scene->jobId)->value('state'),
    ]);

    expect(json_decode((string) $requested, true)['collides_with_appointment_id'])->toBe($offer)
        ->and($expiring)->toHaveCount(1)
        ->and($expiring[0]->batched_at)->toBeNull()
        ->and($states)->toBe(['awaiting_customer', 'awaiting_tradesman'])
        ->and(customerStepWatcherJobs($this->scene->company))->toContain($otherRoom);
});
