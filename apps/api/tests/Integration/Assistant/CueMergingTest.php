<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueUpdated;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\Schema\ForbiddenFields;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Turns;
use Tests\Support\CheckConstraints;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Rooms;

/*
 * Tabulka testů #223, slučování: podněty slučuje jen zámek subjektu, tah vezme všechny čekající a
 * každá událost budí hned. Šev podnětů: `RecordCue` a konzument na vstupu, `TakeCues` na začátku tahu.
 * Řádky „tři události“ a „událost během tahu“ jsou i se skutečným tahem `watcher` a fake modelem (#1093).
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
});

/** @return array{Company, string} firma a místnost Nováka v režimu „mluvím jen já“, kde zpráva budí parťáka */
function novakWhoWakesThinking(): array
{
    $company = Companies::create('Hájek podlahy');
    $first = Rooms::sms($company, '+420777123456', 'Kape mi baterie.');
    Outbound::silent($company, (string) $first->senderPersonId);
    app(EventConsumers::class)->run();
    Queue::fake([RunAssistantTurn::class]);

    return [$company, (string) $first->roomId];
}

function novakWrites(Company $company, string $message): void
{
    Rooms::sms($company, '+420777123456', $message);
    app(EventConsumers::class)->run();
}

/** @return list<string> ID podnětů, které tah vzal */
function turnTakesCues(Company $company, string $room, string $turn): array
{
    return CompanyActions::run($company, new TakeCues('room', $room, $turn), "cues:take:{$turn}")->data['cue_ids'];
}

/** @return list<AssistantCue> */
function cuesOfRoom(Company $company, string $room): array
{
    return CompanyContext::run($company->id, fn () => array_values(AssistantCue::query()->where('subject_id', $room)->orderBy('created_at')->orderBy('id')->get()->all()));
}

function roomAwaitsTurn(Company $company, string $room): bool
{
    return CompanyContext::run($company->id, fn () => AssistantCue::awaitingTurn('room', $room, now())->exists());
}

function watcherJobs(string $room): int
{
    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->subjectId === $room)->count();
}

it('tři události k Novákovi za sebou, tah ještě nezačal: jeden tah vezme všechny tři; merged se nepoužije', function () {
    [$a, $room] = novakWhoWakesThinking();
    novakWrites($a, 'Kohoutek kape.');
    novakWrites($a, 'A ještě sifon.');
    novakWrites($a, 'Doma jsem po páté.');
    $turn = (string) Str::uuid7();

    $taken = turnTakesCues($a, $room, $turn);
    $cues = cuesOfRoom($a, $room);

    expect($cues)->toHaveCount(3)
        ->and($taken)->toEqualCanonicalizing(array_column(array_map(fn (AssistantCue $cue) => $cue->only('id'), $cues), 'id'));

    foreach ($cues as $cue) {
        expect($cue->status)->toBe(CueStatus::Thought)
            ->and($cue->turn_id)->toBe($turn)
            ->and($cue->merged_into)->toBeNull();
    }
    // Každá událost poslala svůj job, tah založí jen první: další joby nemají co vzít.
    expect(watcherJobs($room))->toBe(3)
        ->and(turnTakesCues($a, $room, (string) Str::uuid7()))->toBe([])
        ->and(roomAwaitsTurn($a, $room))->toBeFalse();

    // Deník událostí říká o každém podnětu, který tah ho vzal.
    $updates = CompanyActions::events($a, 'assistant.cue_updated');
    expect(array_column($updates, 'aggregate_id'))->toEqualCanonicalizing($taken);

    foreach ($updates as $update) {
        expect($update['payload'])->toEqual(['target_type' => 'room', 'target_id' => $room, 'status' => 'thought', 'turn_id' => $turn, 'guard' => null, 'drop_reason' => null, 'merged_into' => null]);
    }
});

it('událost k Novákovi během běžícího tahu watcher: zůstane pending, po tahu se spustí další tah', function () {
    [$a, $room] = novakWhoWakesThinking();
    novakWrites($a, 'Kohoutek kape.');
    $running = (string) Str::uuid7();
    $first = turnTakesCues($a, $room, $running);

    novakWrites($a, 'A ještě sifon.');

    $during = cuesOfRoom($a, $room)[1];
    expect($during->status)->toBe(CueStatus::Pending)
        ->and($during->turn_id)->toBeNull()
        ->and(watcherJobs($room))->toBe(2);

    // Po tahu job pozná, že čeká další podnět (se skutečným tahem níž).
    expect(roomAwaitsTurn($a, $room))->toBeTrue();
    $next = (string) Str::uuid7();
    expect(turnTakesCues($a, $room, $next))->toBe([$during->id])
        ->and(cuesOfRoom($a, $room)[0]->turn_id)->toBe($running)
        ->and(cuesOfRoom($a, $room)[1]->turn_id)->toBe($next)
        ->and($first)->toHaveCount(1);
});

it('tři události k Novákovi, skutečný tah watcher: jedno volání modelu se všemi třemi, další joby tah nezaloží', function () {
    [$a, $room] = novakWhoWakesThinking();
    novakWrites($a, 'Kohoutek kape.');
    novakWrites($a, 'A ještě sifon.');
    novakWrites($a, 'Doma jsem po páté.');
    $model = FakeModel::swap([Reply::withText('Nic nového.')]);

    expect(watcherJobs($room))->toBe(3)
        ->and(Turns::run($a, $room, AssistantMode::Watcher))->toBeFalse()
        ->and(Turns::run($a, $room, AssistantMode::Watcher))->toBeFalse()
        ->and(Turns::run($a, $room, AssistantMode::Watcher))->toBeFalse();
    [$turn] = Turns::all($a);

    expect(Turns::all($a))->toHaveCount(1)
        ->and($model->prompts())->toHaveCount(1)
        ->and(substr_count(Turns::inputsOf($model->prompts()[0]), '"source":"cue"'))->toBe(3)
        ->and(array_map(fn (AssistantCue $cue) => [$cue->status, $cue->turn_id, $cue->merged_into], cuesOfRoom($a, $room)))
        ->toBe(array_fill(0, 3, [CueStatus::Thought, $turn->id, null]));
});

it('událost k Novákovi během běžícího tahu watcher, skutečný tah: zůstane pending a vezme ji další tah', function () {
    [$a, $room] = novakWhoWakesThinking();
    novakWrites($a, 'Kohoutek kape.');
    $model = FakeModel::swap([
        function (Prompt $prompt) use ($a) {
            novakWrites($a, 'A ještě sifon.');

            return Reply::withText('Nic nového.');
        },
        Reply::withText('Ani teď nic.'),
    ]);

    expect(Turns::run($a, $room, AssistantMode::Watcher))->toBeTrue();
    [$first, $during] = cuesOfRoom($a, $room);
    expect($during->status)->toBe(CueStatus::Pending)
        ->and($during->turn_id)->toBeNull()
        ->and(Turns::run($a, $room, AssistantMode::Watcher))->toBeFalse();
    [$running, $next] = Turns::all($a);

    expect(cuesOfRoom($a, $room)[0]->turn_id)->toBe($running->id)
        ->and(cuesOfRoom($a, $room)[1]->turn_id)->toBe($next->id)
        ->and($model->prompts())->toHaveCount(2)
        ->and(substr_count(Turns::inputsOf($model->prompts()[1]), '"source":"cue"'))->toBe(1)
        ->and($first->turn_id)->toBe($running->id);
});

it('obnova tahu po pádu workeru: tentýž klíč vrátí tytéž podněty a novější nechá dalšímu tahu', function () {
    [$a, $room] = novakWhoWakesThinking();
    novakWrites($a, 'Kohoutek kape.');
    $turn = (string) Str::uuid7();
    $first = turnTakesCues($a, $room, $turn);
    novakWrites($a, 'A ještě sifon.');

    expect(turnTakesCues($a, $room, $turn))->toBe($first)
        ->and(cuesOfRoom($a, $room)[1]->status)->toBe(CueStatus::Pending);
});

it('Bára si řekla revisit_at zítra 9:00, dnes přijde zpráva od Nováka: tah hned; podnět revisit zůstává na zítřek', function () {
    [$a, $room] = novakWhoWakesThinking();
    $revisit = CompanyActions::run($a, new RecordCue('room', $room, CueKind::Revisit, 'decision:1', '2026-11-10T08:00:00Z', '2026-11-10'));

    expect($revisit->data['wake'])->toBeFalse()
        ->and(watcherJobs($room))->toBe(0)
        ->and(roomAwaitsTurn($a, $room))->toBeFalse();

    novakWrites($a, 'Kohoutek kape.');

    expect(watcherJobs($room))->toBe(1);
    $taken = turnTakesCues($a, $room, (string) Str::uuid7());
    $waiting = CompanyContext::run($a->id, fn () => AssistantCue::query()->findOrFail($revisit->data['cue_id']));

    expect($taken)->toHaveCount(1)->not->toContain($waiting->id)
        ->and($waiting->status)->toBe(CueStatus::Pending)
        ->and($waiting->turn_id)->toBeNull()
        ->and($waiting->due_at->toIso8601ZuluString())->toBe('2026-11-10T08:00:00Z');

    // Zítra v 9:00 je na řadě, minutu předtím ještě ne.
    $this->travelTo(Appointments::at('2026-11-10 08:59'));
    expect(roomAwaitsTurn($a, $room))->toBeFalse();
    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    expect(turnTakesCues($a, $room, (string) Str::uuid7()))->toBe([$waiting->id]);
});

it('tah customer se kvůli podnětům nezdrží: podnět nad stropem jde do dávky a zpráva zákazníka pošle job customer hned', function () {
    config(['assistant.cues.subject_daily_turns' => 0]);
    $novak = Appointments::scene();
    app(EventConsumers::class)->run();
    $room = (string) Rooms::sms($novak->company, '+420777123456', 'Kape mi baterie.')->roomId;
    app(EventConsumers::class)->run();
    Queue::fake([RunAssistantTurn::class]);

    $novak->agreed(Appointments::slot('2026-11-11 09:00'));
    app(EventConsumers::class)->run();

    $batched = cuesOfRoom($novak->company, $room);
    expect($batched)->not->toBeEmpty()
        ->and(array_filter($batched, fn (AssistantCue $cue) => $cue->batched_at === null))->toBe([])
        ->and(watcherJobs($room))->toBe(0);

    Rooms::sms($novak->company, '+420777123456', 'A ještě sifon.');
    app(EventConsumers::class)->run();

    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->subjectId, $job->mode] === [$room, AssistantMode::Customer]);
    expect(watcherJobs($room))->toBe(0);
});

it('tah vezme jen svou místnost: druhá místnost firmy a zakázka se stejným ID počkají', function () {
    $a = Companies::create('Hájek podlahy');
    $subject = (string) Str::uuid7();
    $cue = fn (string $type, string $id) => CompanyActions::run($a, new RecordCue($type, $id, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'))->data['cue_id'];
    $mine = $cue('room', $subject);
    $otherRoom = $cue('room', (string) Str::uuid7());
    $sameIdJob = $cue('job', $subject);

    expect(turnTakesCues($a, $subject, (string) Str::uuid7()))->toBe([$mine]);
    $status = fn (string $id) => CompanyContext::run($a->id, fn () => AssistantCue::query()->findOrFail($id))->status;
    expect($status($otherRoom))->toBe(CueStatus::Pending)
        ->and($status($sameIdJob))->toBe(CueStatus::Pending);
});

it('tah bere podněty pod zámkem řádků, ať je nevezmou dva tahy najednou', function () {
    $a = Companies::create('Hájek podlahy');
    $subject = (string) Str::uuid7();
    CompanyActions::run($a, new RecordCue('room', $subject, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries) {
        $queries[] = $query->sql;
    });

    turnTakesCues($a, $subject, (string) Str::uuid7());

    expect(array_filter($queries, fn (string $sql) => str_contains($sql, 'assistant_cues') && str_contains($sql, 'for update')))->not->toBeEmpty();
});

it('timer na zítřek čeká na svůj čas, i když je mezitím událost; zralý timer vezme tah', function () {
    $a = Companies::create('Hájek podlahy');
    $subject = (string) Str::uuid7();
    $timer = fn (string $ref, string $dueAt, string $localDate) => CompanyActions::run($a, new RecordCue('room', $subject, CueKind::Timer, $ref, $dueAt, $localDate))->data;
    $tomorrow = $timer('timer:zitra', '2026-11-10T08:00:00Z', '2026-11-10');
    $ripe = $timer('timer:zraly', '2026-11-09T08:00:00Z', '2026-11-09');

    // Budí jen událost: `timer` job nepošle, ani zralý. Zralý vzbudí plánovač.
    expect($tomorrow['wake'])->toBeFalse()
        ->and($ripe['wake'])->toBeFalse()
        ->and(watcherJobs($subject))->toBe(0)
        ->and(turnTakesCues($a, $subject, (string) Str::uuid7()))->toBe([$ripe['cue_id']]);

    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    expect(turnTakesCues($a, $subject, (string) Str::uuid7()))->toBe([$tomorrow['cue_id']]);
});

it('událost je na řadě hned, i když jsou hodiny aplikace za hodinami databáze', function () {
    $a = Companies::create('Hájek podlahy');
    $subject = (string) Str::uuid7();
    $cue = CompanyActions::run($a, new RecordCue('room', $subject, CueKind::Event, (string) Str::uuid7(), now()->addSeconds(5)->toIso8601ZuluString('microsecond'), '2026-11-09'))->data;

    expect($cue['wake'])->toBeTrue()
        ->and(roomAwaitsTurn($a, $subject))->toBeTrue()
        ->and(turnTakesCues($a, $subject, (string) Str::uuid7()))->toBe([$cue['cue_id']]);
});

it('podnět jiné firmy tah nevezme, ani se stejným subjektem', function () {
    [$a, $room] = novakWhoWakesThinking();
    novakWrites($a, 'Kohoutek kape.');
    $b = Companies::create('Novák instalace');

    expect(turnTakesCues($b, $room, (string) Str::uuid7()))->toBe([])
        ->and(cuesOfRoom($a, $room)[0]->status)->toBe(CueStatus::Pending);
});

it('stav i druh podnětu v kódu odpovídají CHECK, událost je bez osobních údajů', function () {
    expect(CheckConstraints::values('assistant_cues_kind_check'))->toBe(array_column(CueKind::cases(), 'value'))
        ->and(CheckConstraints::values('assistant_cues_status_check'))->toBe(array_column(CueStatus::cases(), 'value'))
        ->and(ForbiddenFields::in(new CueUpdated))->toBe([]);
});
