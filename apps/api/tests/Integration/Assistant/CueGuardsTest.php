<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Rooms;

/*
 * Tabulka testů #223, strop tahů na subjekt: pojistka proti spuštění bez konce, ne pravidlo, kdy se
 * Bára ozve. Šev podnětů, s reálnou výchozí hodnotou 20 z konfigurace. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    $this->company = Companies::create('Hájek podlahy');
    $this->room = (string) Str::uuid7();
});

/** @return array{created: bool, cue_id: string, wake: bool} */
function recordEventCue(Company $company, string $subject, string $localDate = '2026-11-09'): array
{
    return CompanyActions::run($company, new RecordCue('room', $subject, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), $localDate))->data;
}

/** @return list<string> */
function takeCuesOf(Company $company, string $subject, ?string $turn = null): array
{
    return CompanyActions::run($company, new TakeCues('room', $subject, $turn ?? (string) Str::uuid7()))->data['cue_ids'];
}

/** Bára se nad subjektem zamyslela `$times`krát, každý tah nad jedním podnětem. */
function thinkTurns(Company $company, string $subject, int $times, string $localDate = '2026-11-09'): void
{
    for ($i = 0; $i < $times; $i++) {
        recordEventCue($company, $subject, $localDate);
        takeCuesOf($company, $subject);
    }
}

/**
 * Zralé podněty `timer`, od nejstaršího po nejnovější.
 *
 * @return list<string>
 */
function ripeTimers(Company $company, string $subject, int $count): array
{
    return array_map(
        fn (int $i) => CompanyActions::run($company, new RecordCue('room', $subject, CueKind::Timer, "timer:{$i}", now()->subMinutes(60 - $i)->toIso8601ZuluString('microsecond'), '2026-11-09'))->data['cue_id'],
        range(1, $count),
    );
}

function cueById(Company $company, string $id): AssistantCue
{
    return CompanyContext::run($company->id, fn () => AssistantCue::query()->findOrFail($id));
}

it('21. podnět k témuž subjektu za den: sloučí se do dávky s due_at = teď + 30 min; nic se neztratí', function () {
    thinkTurns($this->company, $this->room, 20);

    $cue = recordEventCue($this->company, $this->room);
    $batched = cueById($this->company, $cue['cue_id']);

    expect($cue['wake'])->toBeFalse()
        ->and($batched->status)->toBe(CueStatus::Pending)
        ->and($batched->batched_at?->equalTo(now()))->toBeTrue()
        ->and($batched->due_at->equalTo(now()->addMinutes(30)))->toBeTrue();
    // Událost v deníku říká, která stráž podnět přesunula.
    $events = array_values(array_filter(CompanyActions::events($this->company, 'assistant.cue_updated'), fn (array $event) => $event['aggregate_id'] === $batched->id));
    expect($events)->toHaveCount(1)
        ->and($events[0]['payload'])->toEqual(['target_type' => 'room', 'target_id' => $this->room, 'status' => 'pending', 'turn_id' => null, 'guard' => 'subject_daily_cap', 'drop_reason' => null, 'merged_into' => null]);

    // Dřív než za 30 minut ho tah nevezme; pak ano, i když je subjekt pořád nad stropem.
    $this->travelTo(now()->addMinutes(29));
    expect(takeCuesOf($this->company, $this->room))->toBe([]);
    $this->travelTo(now()->addMinute());
    expect(takeCuesOf($this->company, $this->room))->toBe([$batched->id]);
});

it('21. podnět přes konzumenta: job watcher se nepošle, dokud je dávka', function () {
    $first = Rooms::sms($this->company, '+420777123456', 'Kape mi baterie.');
    Outbound::silent($this->company, (string) $first->senderPersonId);
    app(EventConsumers::class)->run();
    // Den podnětu z události určí databáze: další tahy se počítají do něj.
    Rooms::sms($this->company, '+420777123456', 'Kohoutek kape.');
    app(EventConsumers::class)->run();
    $today = CompanyContext::run($this->company->id, fn () => AssistantCue::query()->sole())->local_date;
    takeCuesOf($this->company, (string) $first->roomId);
    thinkTurns($this->company, (string) $first->roomId, 19, $today);
    Queue::fake([RunAssistantTurn::class]);

    Rooms::sms($this->company, '+420777123456', 'A ještě sifon.');
    app(EventConsumers::class)->run();

    Queue::assertNotPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher);
    $cue = CompanyContext::run($this->company->id, fn () => AssistantCue::query()->whereNotNull('batched_at')->sole());
    expect($cue->subject_id)->toBe($first->roomId);
});

it('21 podnětů za sebou, tah ještě nezačal: 21. jde do dávky a prvních 20 vezme jeden tah', function () {
    $woken = array_map(fn () => recordEventCue($this->company, $this->room)['wake'], range(1, 21));

    expect(array_slice($woken, 0, 20))->each->toBeTrue()
        ->and($woken[20])->toBeFalse()
        ->and(takeCuesOf($this->company, $this->room))->toHaveCount(20);
});

it('další podnět se přidá k dávce, která běží, a vezme je jeden tah', function () {
    thinkTurns($this->company, $this->room, 20);
    $first = recordEventCue($this->company, $this->room);
    $dueAt = cueById($this->company, $first['cue_id'])->due_at;

    $this->travelTo(now()->addMinutes(10));
    $second = recordEventCue($this->company, $this->room);

    expect(cueById($this->company, $second['cue_id'])->due_at->equalTo($dueAt))->toBeTrue();
    $this->travelTo(CarbonImmutable::instance($dueAt));
    $turn = (string) Str::uuid7();
    expect(takeCuesOf($this->company, $this->room, $turn))->toEqualCanonicalizing([$first['cue_id'], $second['cue_id']]);
});

it('strop počítá tahy, ne podněty: tři podněty v jednom tahu jsou jeden tah', function () {
    array_map(fn () => recordEventCue($this->company, $this->room), range(1, 3));
    takeCuesOf($this->company, $this->room);
    thinkTurns($this->company, $this->room, 18);

    expect(recordEventCue($this->company, $this->room)['wake'])->toBeTrue();
    takeCuesOf($this->company, $this->room);
    expect(recordEventCue($this->company, $this->room)['wake'])->toBeFalse();
});

it('strop platí i na začátku tahu: podnět, který prošel před odesláním jobu, tah nevezme, když se mezitím strop naplnil', function () {
    $cue = recordEventCue($this->company, $this->room);
    expect($cue['wake'])->toBeTrue();

    foreach (range(1, 20) as $i) {
        CompanyActions::run($this->company, new InsertRow('assistant_cues', [
            'id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'subject_type' => 'room', 'subject_id' => $this->room,
            'kind' => 'event', 'source_ref' => "jiny-tah-{$i}", 'due_at' => now(), 'status' => 'thought', 'turn_id' => (string) Str::uuid7(), 'local_date' => '2026-11-09',
        ]));
    }

    expect(takeCuesOf($this->company, $this->room))->toBe([]);
    $batched = cueById($this->company, $cue['cue_id']);
    expect($batched->status)->toBe(CueStatus::Pending)
        ->and($batched->due_at->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('revisit nad stropem jde do dávky a po ní ho tah vezme', function () {
    $revisit = CompanyActions::run($this->company, new RecordCue('room', $this->room, CueKind::Revisit, 'decision:1', '2026-11-09T10:00:00Z', '2026-11-09'))->data;
    thinkTurns($this->company, $this->room, 20);

    $this->travelTo(Appointments::at('2026-11-09 11:00'));
    expect(takeCuesOf($this->company, $this->room))->toBe([]);
    $batched = cueById($this->company, $revisit['cue_id']);
    expect($batched->due_at->equalTo(now()->addMinutes(30)))->toBeTrue();

    $this->travelTo(now()->addMinutes(30));
    expect(takeCuesOf($this->company, $this->room))->toBe([$revisit['cue_id']]);
});

it('strop poradu nezdrží', function () {
    $company = (string) Str::uuid7();
    $clock = fn (string $ref) => CompanyActions::run($this->company, new RecordCue('company', $company, CueKind::Clock, $ref, '2026-11-09T08:00:00Z', '2026-11-09'))->data['cue_id'];
    foreach (range(1, 20) as $i) {
        CompanyActions::run($this->company, new InsertRow('assistant_cues', [
            'id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'subject_type' => 'company', 'subject_id' => $company,
            'kind' => 'event', 'source_ref' => "jiny-tah-{$i}", 'due_at' => now(), 'status' => 'thought', 'turn_id' => (string) Str::uuid7(), 'local_date' => '2026-11-09',
        ]));
    }
    $id = $clock('briefing:morning');

    expect(CompanyActions::run($this->company, new TakeCues('company', $company, (string) Str::uuid7()))->data['cue_ids'])->toBe([$id]);
});

it('tahy porady se do stropu nepočítají: po 20 poradách událost dál budí', function () {
    $company = (string) Str::uuid7();
    foreach (range(1, 20) as $i) {
        $briefing = CompanyActions::run($this->company, new RecordCue('company', $company, CueKind::Clock, "briefing:{$i}", '2026-11-09T08:00:00Z', '2026-11-09'))->data['cue_id'];
        expect(CompanyActions::run($this->company, new TakeCues('company', $company, (string) Str::uuid7()))->data['cue_ids'])->toBe([$briefing]);
    }

    $event = CompanyActions::run($this->company, new RecordCue('company', $company, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'))->data;

    expect($event['wake'])->toBeTrue();
});

it('strop je na den firmy: další den se počítá znovu', function () {
    thinkTurns($this->company, $this->room, 20);
    expect(recordEventCue($this->company, $this->room)['wake'])->toBeFalse();

    expect(recordEventCue($this->company, $this->room, '2026-11-10')['wake'])->toBeTrue();
});

it('dávka přes půlnoc firmy patří do nového dne', function () {
    $this->travelTo(Appointments::at('2026-11-09 23:50'));
    thinkTurns($this->company, $this->room, 20);

    $cue = cueById($this->company, recordEventCue($this->company, $this->room)['cue_id']);

    expect((string) $cue->local_date)->toBe('2026-11-10');
});

it('strop je na subjekt a firmu: jiný člověk ani jiná firma se nepočítají', function () {
    thinkTurns($this->company, $this->room, 20);
    $b = Companies::create('Novák instalace');

    expect(recordEventCue($this->company, (string) Str::uuid7())['wake'])->toBeTrue()
        ->and(recordEventCue($b, $this->room)['wake'])->toBeTrue();
});

it('strop je konfigurace: jde změnit podle pilotu', function () {
    config(['assistant.cues.subject_daily_turns' => 2, 'assistant.cues.batch_minutes' => 5]);
    thinkTurns($this->company, $this->room, 2);

    $cue = recordEventCue($this->company, $this->room);

    expect($cue['wake'])->toBeFalse()
        ->and(cueById($this->company, $cue['cue_id'])->due_at->equalTo(now()->addMinutes(5)))->toBeTrue();
});

it('strop počítá jen svůj subjekt: druhá místnost firmy ani zakázka se stejným ID nedojdou do dávky', function () {
    config(['assistant.cues.subject_daily_turns' => 1]);
    thinkTurns($this->company, $this->room, 1);
    $jobWithSameId = CompanyActions::run($this->company, new RecordCue('job', $this->room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'))->data;

    expect($jobWithSameId['wake'])->toBeTrue()
        ->and(recordEventCue($this->company, (string) Str::uuid7())['wake'])->toBeTrue()
        ->and(recordEventCue($this->company, $this->room)['wake'])->toBeFalse();
});

it('podnět nad stropem se nepřidá k dávce druhé místnosti ani zakázky se stejným ID', function () {
    config(['assistant.cues.subject_daily_turns' => 0]);
    recordEventCue($this->company, $this->room);
    $this->travelTo(now()->addMinutes(10));

    $otherRoom = recordEventCue($this->company, (string) Str::uuid7());
    $sameIdJob = CompanyActions::run($this->company, new RecordCue('job', $this->room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'))->data;

    expect(cueById($this->company, $otherRoom['cue_id'])->due_at->equalTo(now()->addMinutes(30)))->toBeTrue()
        ->and(cueById($this->company, $sameIdJob['cue_id'])->due_at->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('podnět nad stropem se nepřipojí k revisit na zítřek: ten není dávka', function () {
    config(['assistant.cues.subject_daily_turns' => 0]);
    CompanyActions::run($this->company, new RecordCue('room', $this->room, CueKind::Revisit, 'decision:1', '2026-11-10T08:00:00Z', '2026-11-10'));

    $cue = recordEventCue($this->company, $this->room);

    expect(cueById($this->company, $cue['cue_id'])->due_at->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('podnět nad stropem se nepřipojí k dávce, jejíž čas už je pryč: nový čas je teď + 30 min', function () {
    config(['assistant.cues.subject_daily_turns' => 0]);
    recordEventCue($this->company, $this->room);
    $this->travelTo(now()->addMinutes(40));

    $cue = recordEventCue($this->company, $this->room);

    expect(cueById($this->company, $cue['cue_id'])->due_at->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('podnět nad stropem se nepřipojí k dávce, kterou už vzal tah', function () {
    config(['assistant.cues.subject_daily_turns' => 0]);
    CompanyActions::run($this->company, new InsertRow('assistant_cues', [
        'id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'subject_type' => 'room', 'subject_id' => $this->room,
        'kind' => 'event', 'source_ref' => 'vzata-davka', 'due_at' => now()->addMinutes(10), 'batched_at' => now(), 'status' => 'thought', 'turn_id' => (string) Str::uuid7(), 'local_date' => '2026-11-09',
    ]));

    $cue = recordEventCue($this->company, $this->room);

    expect(cueById($this->company, $cue['cue_id'])->due_at->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('zralý timer nad stropem jde do dávky: počítá se do stropu jako každá reakce', function () {
    config(['assistant.cues.subject_daily_turns' => 1]);
    thinkTurns($this->company, $this->room, 1);
    $timer = CompanyActions::run($this->company, new RecordCue('room', $this->room, CueKind::Timer, 'timer:1', '2026-11-09T08:00:00Z', '2026-11-09'))->data;

    expect(takeCuesOf($this->company, $this->room))->toBe([])
        ->and(cueById($this->company, $timer['cue_id'])->due_at->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('tah těsně pod stropem vezme nejstarší zralé podněty a počkat nechá nejnovější', function () {
    thinkTurns($this->company, $this->room, 18);
    $timers = ripeTimers($this->company, $this->room, 3);

    expect(takeCuesOf($this->company, $this->room))->toBe(array_slice($timers, 0, 2));
    $newest = cueById($this->company, $timers[2]);
    expect($newest->status)->toBe(CueStatus::Pending)
        ->and($newest->batched_at)->not->toBeNull();
});

it('víc zralých podnětů, než je strop: tah vezme 20 nejstarších a zbytek počká', function () {
    $timers = ripeTimers($this->company, $this->room, 25);

    expect(takeCuesOf($this->company, $this->room))->toBe(array_slice($timers, 0, 20));

    foreach (array_slice($timers, 20) as $id) {
        $waiting = cueById($this->company, $id);
        expect($waiting->status)->toBe(CueStatus::Pending)
            ->and($waiting->batched_at)->not->toBeNull();
    }
});
