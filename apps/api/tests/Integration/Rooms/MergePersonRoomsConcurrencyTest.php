<?php

use App\Domain\Appointments\Offers\RecordTimeOffers;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\Outbound\Actions\QueueMessage;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\TimeOfferFixtures;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Šev 1 (#1112): souběh kroku místností při sloučení lidí se skutečnými procesy.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zpráva do skrytého hovoru přiřazeného sloučenému přijde během sloučení | skončí v místnosti výsledného, ne ve staré |
 * | řemeslník během sloučení píše do staré místnosti sloučeného | zpráva se zařadí v místnosti výsledného |
 * | vrácení přiřazení hovoru sloučeného během sloučení | vrátí zprávy hovoru z místnosti výsledného |
 * | sloučení vyššího ID do nižšího | místnost nižšího zamkne dřív, než se zastaví na vyšším |
 * | odpověď s nabídkou času do místnosti sloučeného čeká na rozběhnuté sloučení (#1113, D3b) | bez deadlocku, zpráva i nabídka u výsledného |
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

const ROOM_MERGE_UNASSIGN_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'room_merge_test'");
    $result = app(App\Domain\Actions\Actions::class)->run(
        App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]),
        new App\Domain\Rooms\Actions\UnassignRoom($argv[3]),
    );
    echo json_encode(['outcome' => $result->outcome->value, 'target_room_id' => $result->data['target_room_id'] ?? null, 'moved_count' => $result->data['moved_count'] ?? null]);
    PHP;

/**
 * Odpověď s nabídkou času v jedné transakci, jak ji posílá schválená odpověď (`CustomerReplyCommand`) i tah
 * (`CustomerDelivery`): nejdřív zařazení zprávy ({@see QueueMessage}), pak zápis nabídky ({@see RecordTimeOffers})
 * pro zákazníka místnosti po odeslání, jako `ReplyClaims`.
 */
const ROOM_MERGE_OFFER_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'room_merge_test'");
    $output = Illuminate\Support\Facades\DB::transaction(function () use ($argv) {
        $sent = app(App\Domain\Rooms\Outbound\CustomerOutbox::class)->send(
            App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]),
            $argv[3],
            new App\Domain\Rooms\Outbound\Tradesman\TradesmanText('Můžu ve středu v 8.'),
            App\Domain\Rooms\InitiatedBy::Tradesman,
            'test:offer',
        );
        $person = App\Support\Tenancy\CompanyContext::run($argv[1], fn () => App\Domain\Rooms\RoomCustomer::of($argv[3]));
        $offers = app(App\Domain\Actions\Actions::class)->run(
            App\Domain\Actions\Actor::system($argv[1]),
            new App\Domain\Appointments\Offers\RecordTimeOffers((string) $person, (string) $sent->data['message_id'], now()->toIso8601String(), json_decode($argv[4], true)),
        );

        return ['room_id' => $sent->data['room_id'] ?? null, 'outcome' => $sent->outcome->value, 'offers' => $offers->outcome->value];
    });
    echo json_encode($output);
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

it('odpověď s nabídkou do místnosti sloučeného počká na rozběhnuté sloučení a skončí bez deadlocku u výsledného', function () {
    // Scéna s kalendářem: lhůta nabídky se počítá z pracovní doby. Výsledný je zákazník scény.
    $scene = Appointments::scene();
    [$company, $into, $worker] = [$scene->company, $scene->customerId, $scene->workerId];
    $old = Rooms::sms($company, '+420777000222', 'Můžete ve středu?');
    $from = (string) $old->senderPersonId;
    $offer = TimeOfferFixtures::rows($scene, Appointments::slot('2026-11-11 08:00'));
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        // Sloučení čeká na sloučeného člověka první, odpověď za ním. Odpověď, která by držela místnost a čekala na
        // člověka, by se sloučením (drží člověka, čeká na místnost) skončila deadlockem.
        $owner->select('select id from persons where id = ? for update', [$from]);
        $processes['merge'] = AppProcess::start(ROOM_MERGE_SCRIPT, [$company->id, $from, $into]);
        AppProcess::waitUntilBlocked('room_merge_test', 1, $processes);
        $processes['reply'] = AppProcess::start(ROOM_MERGE_OFFER_SCRIPT, [$company->id, $worker, (string) $old->roomId, json_encode($offer, JSON_THROW_ON_ERROR)]);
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
        ->and(json_decode($processes['reply']->getOutput(), true))->toBe(['room_id' => HoldTurns::room($scene), 'outcome' => 'ok', 'offers' => 'ok'])
        ->and($owner->table('time_offers')->where('company_id', $company->id)->pluck('person_id')->all())->toBe([$into])
        ->and($owner->table('room_messages')->where('room_id', $old->roomId)->count())->toBe(0);
});
