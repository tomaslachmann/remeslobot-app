<?php

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Offers\RecordTimeOffers;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\Outbound\Actions\QueueMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\ScriptClock;
use Tests\Support\Assistant\TimeOfferFixtures;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Šev 1 (#1112): souběh kroku místností při sloučení lidí se skutečnými procesy.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zpráva do skrytého hovoru přiřazeného sloučenému přijde během sloučení | skončí v místnosti výsledného, ne ve staré |
 * | řemeslník během sloučení píše do staré místnosti sloučeného | zpráva se zařadí v místnosti výsledného |
 * | vrácení přiřazení hovoru sloučeného během sloučení | vrátí zprávy hovoru z místnosti výsledného |
 * | vrácení místnosti sloučeného, zatímco jiný zápis drží sloučeného člověka (#1113, L2) | `person_merged` bez čekání na člověka |
 * | přiřazení anonymní místnosti sloučenému během sloučení (#1113, review #1370 R8) | čeká na člověka bez zámku místnosti, pak `person_merged` |
 * | sloučení vyššího ID do nižšího | místnost nižšího zamkne dřív, než se zastaví na vyšším |
 * | schválená karta s nabídkou času do místnosti sloučeného čeká na rozběhnuté sloučení (#1113, D3b) | bez deadlocku, zpráva i nabídka u výsledného |
 * | zpráva relace výlohy sloučeného přijde během sloučení (#1113, D4) | počká na člověka a skončí u výsledného, i s autorem |
 */

uses(CleanDatabase::class);

const ROOM_MERGE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'room_merge_test'");
    $result = app(App\Domain\Actions\Actions::class)->run(
        App\Domain\Actions\Actor::tradesman($argv[1], '0190a000-0000-7000-8000-000000000001'),
        new App\Domain\People\Actions\MergePersons($argv[2], $argv[3]),
    );
    echo json_encode(['outcome' => $result->outcome->value, 'code' => $result->data['code'] ?? null]);
    PHP;

const ROOM_MERGE_RECEIVE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'room_merge_test'");
    $received = app(App\Domain\Rooms\Inbox::class)->receive(
        $argv[1],
        new App\Domain\Rooms\IncomingMessage('phone', 'telnyx', $argv[2], 'Zase z hovoru.', conversationKey: 'call-1'),
    );
    echo json_encode(['room_id' => $received->roomId, 'outcome' => $received->rejected === null ? 'ok' : 'rejected']);
    PHP;

const ROOM_MERGE_QUEUE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'room_merge_test'");
    $result = app(App\Domain\Rooms\Outbound\CustomerOutbox::class)->send(
        App\Domain\Actions\Actor::tradesman($argv[1], '0190a000-0000-7000-8000-000000000001'),
        $argv[3],
        new App\Domain\Rooms\Outbound\Tradesman\TradesmanText('Ozvu se zítra.'),
        App\Domain\Rooms\InitiatedBy::Tradesman,
        'test:'.$argv[2],
    );
    echo json_encode(['room_id' => $result->data['room_id'] ?? null, 'outcome' => $result->outcome->value]);
    PHP;

const ROOM_MERGE_ASSIGN_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'room_merge_test'");
    $result = app(App\Domain\Actions\Actions::class)->run(
        App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]),
        new App\Domain\Rooms\Actions\AssignRoom($argv[3], $argv[4]),
    );
    echo json_encode(['outcome' => $result->outcome->value, 'code' => $result->data['code'] ?? null, 'person_id' => $result->data['person_id'] ?? null]);
    PHP;

const ROOM_MERGE_UNASSIGN_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'room_merge_test'");
    $result = app(App\Domain\Actions\Actions::class)->run(
        App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]),
        new App\Domain\Rooms\Actions\UnassignRoom($argv[3]),
    );
    echo json_encode(['outcome' => $result->outcome->value, 'target_room_id' => $result->data['target_room_id'] ?? null, 'moved_count' => $result->data['moved_count'] ?? null]);
    PHP;

/**
 * Vyřízení schválené karty s odpovědí s nabídkou času po skutečné cestě: exekutor návrhů provede odpověď
 * (`CustomerReplyCommand`), která v transakci konzumenta zařadí zprávu ({@see QueueMessage}) a zapíše nabídku
 * ({@see RecordTimeOffers}, přes `ReplyClaims`). Podproces běží na hodinách testu, s modelem `fake` a jen
 * s exekutorem, aby nesáhl na jiné konzumenty.
 */
const ROOM_MERGE_CARD_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'room_merge_test'");
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse($argv[1]));
    Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::parse($argv[1]));
    $consumers = new App\Domain\Events\EventConsumers([app(App\Domain\Proposals\Execution\ProposalExecutor::class)], app(App\Domain\Events\EventLog::class));
    echo json_encode(['processed' => $consumers->run()]);
    PHP;

const ROOM_MERGE_STOREFRONT_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'room_merge_test'");
    $received = app(App\Domain\Rooms\Inbox::class)->receive(
        $argv[1],
        new App\Domain\Rooms\IncomingMessage('storefront', 'storefront', $argv[2], 'Ještě jedna věc.', senderPersonId: $argv[3]),
    );
    echo json_encode(['room_id' => $received->roomId, 'author' => $received->senderPersonId]);
    PHP;

/** Zámek místnosti člověka, jak ho bere {@see RoomRecords::forPerson()}. */
function personRoomLock(ConnectionInterface $connection, string $companyId, string $personId, bool $try = false): ?bool
{
    $key = TransactionLock::key('room', "{$companyId}:person:{$personId}");
    $rows = $connection->select(($try ? 'select pg_try_advisory_xact_lock' : 'select pg_advisory_xact_lock').'(hashtextextended(?, 0)) as locked', [$key]);

    return $try ? (bool) $rows[0]->locked : null;
}

it('zpráva, která během sloučení čeká na místnost sloučeného, skončí v místnosti výsledného', function (string $script) {
    [$company] = Companies::two();
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $from = People::create($company, 'Jana H.', '+420777000222');
    $target = Rooms::sms($company, '+420777000111', 'Dobrý den.');
    $old = Rooms::sms($company, '+420777000222', 'Píšu z druhého čísla.');
    $hidden = Rooms::hiddenCall($company, 'call-1');
    expect(CompanyActions::run($company, new AssignRoom((string) $hidden->roomId, $from))->ok())->toBeTrue();
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        // Místnost sloučeného drží někdo jiný: sloučení na ni čeká a zpráva (příjem do hovoru, který přes ni vede,
        // nebo zařazení do ní) za ním.
        personRoomLock($owner, $company->id, $from);
        $processes['merge'] = AppProcess::start(ROOM_MERGE_SCRIPT, [$company->id, $from, $into]);
        AppProcess::waitUntilBlocked('room_merge_test', 1, $processes);
        $processes['message'] = AppProcess::start($script, [$company->id, (string) Str::uuid7(), (string) $old->roomId]);
        AppProcess::waitUntilBlocked('room_merge_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }

    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
    }
    $merged = json_decode($processes['merge']->getOutput(), true);
    $message = json_decode($processes['message']->getOutput(), true);

    expect($merged)->toBe(['outcome' => 'ok', 'code' => null])
        ->and($message)->toBe(['room_id' => $target->roomId, 'outcome' => 'ok'])
        ->and($owner->table('room_messages')->where('room_id', $old->roomId)->count())->toBe(0);
})->with(['příjem do přiřazeného hovoru' => [ROOM_MERGE_RECEIVE_SCRIPT], 'zařazení do staré místnosti' => [ROOM_MERGE_QUEUE_SCRIPT]]);

it('vrácení přiřazení hovoru sloučeného, které čeká na sloučení, vrátí zprávy hovoru z místnosti výsledného', function () {
    [$company] = Companies::two();
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $from = People::create($company, 'Jana H.', '+420777000222');
    $target = Rooms::sms($company, '+420777000111', 'Dobrý den.');
    Rooms::sms($company, '+420777000222', 'Píšu z druhého čísla.');
    $hidden = Rooms::hiddenCall($company, 'call-1');
    expect(CompanyActions::run($company, new AssignRoom((string) $hidden->roomId, $from))->ok())->toBeTrue();
    $tradesman = Proposals::tradesman($company);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        personRoomLock($owner, $company->id, $from);
        $processes['merge'] = AppProcess::start(ROOM_MERGE_SCRIPT, [$company->id, $from, $into]);
        AppProcess::waitUntilBlocked('room_merge_test', 1, $processes);
        $processes['unassign'] = AppProcess::start(ROOM_MERGE_UNASSIGN_SCRIPT, [$company->id, $tradesman, (string) $hidden->roomId]);
        AppProcess::waitUntilBlocked('room_merge_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }

    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
    }

    expect(json_decode($processes['merge']->getOutput(), true))->toBe(['outcome' => 'ok', 'code' => null])
        ->and(json_decode($processes['unassign']->getOutput(), true))->toBe(['outcome' => 'ok', 'target_room_id' => $target->roomId, 'moved_count' => 1])
        ->and($owner->table('room_messages')->where('room_id', $hidden->roomId)->pluck('id')->all())->toBe([$hidden->messageId]);
});

it('vrácení místnosti sloučeného odmítne bez zámku člověka a nečeká na zápis, který člověka drží', function () {
    $company = Companies::create('Hájek podlahy');
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $old = Rooms::sms($company, '+420777000222', 'Dobrý den.');
    People::merge($company, (string) $old->senderPersonId, $into);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();

    try {
        // Zámek člověka by vrácení zastavil za tímhle zámkem; „člověk před místností“ platí bez něj (review #1370, L2).
        $owner->select('select id from persons where id = ? for update', [$old->senderPersonId]);
        DB::statement("set lock_timeout = '2s'");
        $result = CompanyActions::run($company, new UnassignRoom((string) $old->roomId), actor: Actor::tradesman($company->id, Proposals::tradesman($company)));
    } finally {
        DB::statement('reset lock_timeout');
        $owner->rollBack();
    }

    expect($result->rejectionCode(''))->toBe(UnmergedPerson::MERGED)
        ->and($result->data['person_id'])->toBe($into);
});

it('přiřazení anonymní místnosti sloučenému čeká na člověka dřív, než zamkne místnost, a pak se odmítne', function () {
    $company = Companies::create('Hájek podlahy');
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $from = People::create($company, 'Jana H.', '+420777000222');
    $hidden = (string) Rooms::hiddenCall($company, 'call-1')->roomId;
    $tradesman = Proposals::tradesman($company);
    $owner = DB::connection(Connections::OWNER);
    $roomKey = TransactionLock::key('room', "{$company->id}:conversation:".$owner->table('rooms')->where('id', $hidden)->value('conversation_key'));
    $owner->beginTransaction();
    $processes = [];

    try {
        $owner->select('select id from persons where id = ? for update', [$from]);
        $processes['merge'] = AppProcess::start(ROOM_MERGE_SCRIPT, [$company->id, $from, $into]);
        AppProcess::waitUntilBlocked('room_merge_test', 1, $processes);
        $processes['assign'] = AppProcess::start(ROOM_MERGE_ASSIGN_SCRIPT, [$company->id, $tradesman, $hidden, $from]);
        AppProcess::waitUntilBlocked('room_merge_test', 2, $processes);
        // Přiřazení čeká na člověka a anonymní místnost nedrží: člověk před místností, jako sloučení.
        expect($owner->selectOne('select pg_try_advisory_xact_lock(hashtextextended(?, 0)) as locked', [$roomKey])->locked)->toBeTrue();
    } finally {
        $owner->rollBack();
    }

    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
    }

    expect(json_decode($processes['merge']->getOutput(), true))->toBe(['outcome' => 'ok', 'code' => null])
        ->and(json_decode($processes['assign']->getOutput(), true))->toBe(['outcome' => 'rejected', 'code' => UnmergedPerson::MERGED, 'person_id' => $into])
        ->and($owner->table('rooms')->where('id', $hidden)->value('assigned_room_id'))->toBeNull();
});

it('sloučení zamyká místnosti v pořadí podle ID člověka, ne podle toho, kdo se do koho slučuje', function () {
    [$company] = Companies::two();
    $ids = [People::create($company, 'Jana H.', '+420777000111'), People::create($company, 'Jana Horáková', '+420777000222')];
    Rooms::sms($company, '+420777000111', 'Dobrý den.');
    Rooms::sms($company, '+420777000222', 'Píšu z druhého čísla.');
    sort($ids, SORT_STRING);
    [$lower, $higher] = $ids;
    config(['database.connections.owner_probe' => config('database.connections.'.Connections::OWNER)]);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();

    try {
        // Sloučení vyššího ID do nižšího: místnost nižšího musí zamknout dřív, než se zastaví na vyšším.
        personRoomLock($owner, $company->id, $higher);
        $process = AppProcess::start(ROOM_MERGE_SCRIPT, [$company->id, $higher, $lower]);
        AppProcess::waitUntilBlocked('room_merge_test', 1, [$process]);
        $probe = DB::connection('owner_probe');
        $probe->beginTransaction();
        try {
            expect(personRoomLock($probe, $company->id, $lower, try: true))->toBeFalse();
        } finally {
            $probe->rollBack();
        }
    } finally {
        $owner->rollBack();
        DB::purge('owner_probe');
    }

    $process->wait();
    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and(json_decode($process->getOutput(), true))->toBe(['outcome' => 'ok', 'code' => null]);
});

it('schválená karta s nabídkou do místnosti sloučeného počká na rozběhnuté sloučení a skončí bez deadlocku u výsledného', function () {
    // Scéna s kalendářem a kartou z tahu, jako v `TimeOfferHoldTest`. Sloučený je zákazník scény s kartou.
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $at = Appointments::at('2026-11-09 10:00');
    $this->travelTo($at);
    ScriptClock::pin($at);
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    [$old] = TimeOfferFixtures::offerInTurn($scene, $at);
    [$company, $from] = [$scene->company, $scene->customerId];
    $target = Rooms::sms($company, '+420777000222', 'Dobrý den.');
    $into = (string) $target->senderPersonId;
    // Řemeslník kartu schválí dřív, než začne sloučení: konzument bere události až za nejstarší rozběhnutou transakcí.
    Proposals::answer($company, $scene->workerId, TimeOfferFixtures::approvalCard($scene), ['decision' => 'approve']);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        // Sloučení čeká na sloučeného člověka první, karta za ním. Odpověď, která by držela místnost a čekala na
        // člověka, by se sloučením (drží člověka, čeká na místnost) skončila deadlockem.
        $owner->select('select id from persons where id = ? for update', [$from]);
        $processes['merge'] = AppProcess::start(ROOM_MERGE_SCRIPT, [$company->id, $from, $into]);
        AppProcess::waitUntilBlocked('room_merge_test', 1, $processes);
        $processes['card'] = AppProcess::start(ROOM_MERGE_CARD_SCRIPT, [now()->toIso8601ZuluString('microsecond')], ['AI_DRIVER' => 'fake']);
        AppProcess::waitUntilBlocked('room_merge_test', 2, $processes);
        // Odpověď čeká na člověka a místnost sloučeného nedrží.
        expect(personRoomLock($owner, $company->id, $from, try: true))->toBeTrue();
    } finally {
        $owner->rollBack();
    }

    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
    }

    expect(json_decode($processes['merge']->getOutput(), true))->toBe(['outcome' => 'ok', 'code' => null])
        ->and(json_decode($processes['card']->getOutput(), true)['processed'])->toBeGreaterThan(0)
        ->and($owner->table('time_offers')->where('time_offers.company_id', $company->id)->join('room_messages', 'room_messages.id', '=', 'time_offers.message_id')
            ->get(['time_offers.person_id', 'room_messages.room_id'])->map(fn (object $row) => (array) $row)->all())->toBe([['person_id' => $into, 'room_id' => $target->roomId]])
        ->and($owner->table('room_messages')->where('room_id', $old)->count())->toBe(0);
});

it('zpráva relace výlohy sloučeného, která přijde během sloučení, počká na člověka a skončí u výsledného', function () {
    [$company] = Companies::two();
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $from = People::create($company, 'Jana H.', '+420777000222');
    $target = Rooms::sms($company, '+420777000111', 'Dobrý den.');
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        // Sloučení čeká na sloučeného první, příjem s jeho ID z relace výlohy za ním.
        $owner->select('select id from persons where id = ? for update', [$from]);
        $processes['merge'] = AppProcess::start(ROOM_MERGE_SCRIPT, [$company->id, $from, $into]);
        AppProcess::waitUntilBlocked('room_merge_test', 1, $processes);
        $processes['receive'] = AppProcess::start(ROOM_MERGE_STOREFRONT_SCRIPT, [$company->id, (string) Str::uuid7(), $from]);
        AppProcess::waitUntilBlocked('room_merge_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }

    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
    }

    expect(json_decode($processes['merge']->getOutput(), true))->toBe(['outcome' => 'ok', 'code' => null])
        ->and(json_decode($processes['receive']->getOutput(), true))->toBe(['room_id' => $target->roomId, 'author' => $into])
        ->and($owner->table('rooms')->where('person_id', $from)->exists())->toBeFalse();
});
