<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ConversationSummaryComposer;
use App\Domain\Assistant\TurnFailed;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Rooms\Room;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversation\ConversationSummaries;
use Tests\Support\Conversations;

/*
 * Výmaz člověka souběžně s tím, co si parťák zapisuje nebo skládá (#298, díl 2, review #2293).
 *
 * | Souběh | Výsledek |
 * |---|---|
 * | probuzení podnětů (`WakeCue`) mění podněty téhož člověka od nejnovějšího | výmaz počká na zámek firmy, žádný deadlock |
 * | první shrnutí rozhovoru se skládá, výmaz proběhne, než model odpoví | shrnutí se neuloží; další už ano |
 * | shrnutí se právě ukládá | výmaz počká a smaže ho |
 * | hledání v šuplíku běží | zmizí, tah nic nezapíše, opakovaný job skončí bez modelu a další otázku Bára vezme |
 */
uses(CleanDatabase::class);

/** Výmaz člověka `$argv[2]` ve firmě `$argv[1]` za řemeslníka `$argv[3]`. */
const THINKING_ERASURE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'thinking_erasure_test'");
    $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[3]), new App\Domain\People\Actions\ErasePerson($argv[2]));
    echo json_encode(['ok' => $result->ok(), 'erased' => $result->data['erased'] ?? null]);
    PHP;

/**
 * Pustí výmaz zákazníka scény, zatímco `$hold` drží zámky v jiné transakci; až na ně výmaz čeká, proběhne `$whileWaiting`
 * a transakce se potvrdí.
 *
 * @param  Closure(Connection): void  $hold
 * @param  Closure(Connection): void  $whileWaiting
 */
function eraseWhileHeld(Appointments $scene, Closure $hold, Closure $whileWaiting): void
{
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    try {
        $hold($owner);
        $process = AppProcess::start(THINKING_ERASURE_SCRIPT, [$scene->company->id, $scene->customerId, $scene->workerId]);
        AppProcess::waitUntilBlocked('thinking_erasure_test', 1, [$process], seconds: 30);
        $whileWaiting($owner);
        $owner->commit();
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
    }
    $process->wait();

    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and(json_decode($process->getOutput(), true))->toBe(['ok' => true, 'erased' => true]);
}

function heldLock(Connection $connection, string $scope, string $key): void
{
    $connection->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key($scope, $key)]);
}

function eraseCustomer(Appointments $scene): void
{
    expect(CompanyActions::run($scene->company, new ErasePerson($scene->customerId), actor: $scene->tradesman())->ok())->toBeTrue();
}

it('výmaz počká, až probuzení podnětů téhož člověka doběhne, a pak je smaže', function () {
    $scene = Appointments::scene();
    $room = (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
    $owner = DB::connection(Connections::OWNER);
    // Podněty, které založila scéna, by pořadí zámků zamlžily.
    $owner->table('assistant_cues')->where('company_id', $scene->company->id)->delete();
    [$older, $newer] = array_map(function (Carbon $due) use ($owner, $scene, $room): string {
        $owner->table('assistant_cues')->insert([
            'id' => $id = (string) Str::uuid7(), 'company_id' => $scene->company->id, 'subject_type' => 'room', 'subject_id' => $room, 'kind' => 'event',
            'source_ref' => (string) Str::uuid7(), 'due_at' => $due, 'status' => 'pending', 'local_date' => '2026-11-09', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }, [now()->subHours(2), now()->subHour()]);
    $wake = fn (Connection $connection, string $cue): int => $connection->table('assistant_cues')->where('id', $cue)->update(['wake_requested_at' => now()]);

    // Jako `WakeCue`: zámek firmy, pak podněty od nejnovějšího. Kdyby výmaz mezitím držel starší, zamkli by se navzájem.
    eraseWhileHeld($scene, function (Connection $connection) use ($scene, $wake, $newer): void {
        heldLock($connection, 'assistant_cue_admission', $scene->company->id);
        $wake($connection, $newer);
    }, fn (Connection $connection) => $wake($connection, $older));

    expect($owner->table('assistant_cues')->whereIn('id', [$older, $newer])->count())->toBe(0);
});

it('první shrnutí, jehož podklad je z doby před výmazem, se neuloží; další už ano', function () {
    config(['ai.conversation_summary.enabled' => true]);
    $scene = Appointments::scene();
    Conversations::assistantTexts($scene->company, $scene->workerId, ConversationSummaryComposer::THRESHOLD);
    $model = FakeModel::swap([
        function () use ($scene): Reply {
            eraseCustomer($scene);

            return ConversationSummaries::reply('Horáková z Lipové 12 chce opravit kohout.');
        },
        ConversationSummaries::reply('Řešili jste dlažbu.'),
    ]);

    ConversationSummaries::compose($scene->company->id, $scene->workerId);
    $afterErasure = ConversationSummaries::kept($scene->company->id, $scene->workerId);
    ConversationSummaries::compose($scene->company->id, $scene->workerId);

    expect(ConversationSummaries::prompts($model))->toHaveCount(2)
        ->and($afterErasure)->toBeNull()
        ->and(ConversationSummaries::kept($scene->company->id, $scene->workerId)?->text)->toBe('Řešili jste dlažbu.');
});

it('shrnutí, které se při výmazu právě ukládá, výmaz smaže', function () {
    $scene = Appointments::scene();

    eraseWhileHeld($scene, fn (Connection $connection) => heldLock($connection, 'conversation_summary', "{$scene->company->id}:{$scene->workerId}"), function (Connection $connection) use ($scene): void {
        $connection->table('conversation_summaries')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $scene->company->id, 'user_id' => $scene->workerId, 'from_seq' => 1, 'to_seq' => 20,
            'text' => 'Horáková z Lipové 12 chce opravit kohout.', 'composed_at' => now(),
        ]);
    });

    expect(ConversationSummaries::kept($scene->company->id, $scene->workerId))->toBeNull();
});

it('hledání smazané výmazem za běhu tahu: odpověď se nezapíše, opakovaný job model nevolá a další otázku Bára vezme', function () {
    $scene = Appointments::scene();
    $id = DrawerSearches::ask($scene, 'Co dlužím Horákové?');
    $model = FakeModel::swap([
        function () use ($scene): Reply {
            eraseCustomer($scene);

            return Reply::withText('Horákové nic nedlužíš.');
        },
        Reply::withText('Dlažba je u Nováků.'),
    ]);

    expect(fn () => DrawerSearches::runTurn($scene))->toThrow(TurnFailed::class);
    DrawerSearches::runTurn($scene);
    $calls = count($model->prompts());
    $next = DrawerSearches::ask($scene, 'Kde je dlažba?');
    DrawerSearches::runTurn($scene);

    expect($calls)->toBe(1)
        ->and(DrawerSearches::seenBy($scene->company->id, $scene->workerId, $id))->toBeNull()
        ->and(DrawerSearches::of($scene, $next)->answer['sentence'] ?? null)->toBe('Dlažba je u Nováků.')
        ->and(array_column(Turns::all($scene->company), 'state'))->not->toContain('running');
});
