<?php

use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

it('přiřazení a další zprávy téhož rozhovoru používají stejný zámek', function () {
    [$company] = Companies::two();
    $message = Rooms::hiddenCall($company, 'call-1');
    $person = People::create($company, 'Jana', '+420731000111');
    $key = TransactionLock::key('room', $company->id.':conversation:phone:'.hash('sha256', 'call-1'));
    DB::connection(Connections::OWNER)->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    DB::statement("set lock_timeout = '200ms'");
    try {
        expect(fn () => CompanyActions::run($company, new AssignRoom($message->roomId, $person)))->toThrow(QueryException::class, 'lock timeout');
    } finally {
        DB::statement('reset lock_timeout');
        DB::connection(Connections::OWNER)->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    $assigned = CompanyActions::run($company, new AssignRoom($message->roomId, $person));
    expect($assigned->ok())->toBeTrue()
        ->and(Rooms::hiddenCall($company, 'call-1')->roomId)->toBe($assigned->data['room_id']);
});

it('po přesunu jsou zprávy se stejným časem řazeny podle ID', function () {
    [$company] = Companies::two();
    $person = People::create($company, 'Jana', '+420731000111');
    $one = Rooms::sms($company, '+420731000111', 'jedna');
    $two = Rooms::hiddenCall($company, 'call-2', 'dva');
    $three = Rooms::hiddenCall($company, 'call-2', 'tři');
    DB::connection(Connections::OWNER)->table('room_messages')->whereIn('id', [$one->messageId, $two->messageId, $three->messageId])
        ->update(['created_at' => '2026-01-01 10:00:00+00']);
    $reverseIds = ['ffffffff-ffff-7fff-8fff-fffffffffff1', 'ffffffff-ffff-7fff-8fff-fffffffffff3', 'ffffffff-ffff-7fff-8fff-fffffffffff2'];
    foreach ([$one->messageId, $two->messageId, $three->messageId] as $index => $oldId) {
        DB::connection(Connections::OWNER)->table('room_messages')->where('id', $oldId)->update(['id' => $reverseIds[$index]]);
    }
    $result = CompanyActions::run($company, new AssignRoom($two->roomId, $person));
    $expected = $reverseIds;
    sort($expected);
    $actual = CompanyContext::run($company->id, function () use ($result) {
        DB::statement('set enable_indexscan = off');
        DB::statement('set enable_bitmapscan = off');
        try {
            return array_map(fn ($message) => $message->id, app(RoomTimeline::class)->history($result->data['room_id'], null, null, 20));
        } finally {
            DB::statement('reset enable_indexscan');
            DB::statement('reset enable_bitmapscan');
        }
    });
    expect($actual)->toBe($expected);
});

it('dva souběžné pokusy o přiřazení skončí právě jedním úspěchem', function () {
    [$company] = Companies::two();
    $message = Rooms::hiddenCall($company, 'race');
    $first = People::create($company, 'Jana', '+420731000111');
    $second = People::create($company, 'Petr', '+420731000222');
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $key = TransactionLock::key('room', $company->id.':conversation:phone:'.hash('sha256', 'race'));
    $owner->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    $script = <<<'CODE'
        Illuminate\Support\Facades\DB::statement("set application_name = 'room_assignment_race'");
        $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[1]), new App\Domain\Rooms\Actions\AssignRoom($argv[2], $argv[3]));
        echo $result->outcome->value;
        CODE;
    $processes = [];
    try {
        foreach ([$first, $second] as $person) {
            $processes[] = AppProcess::start($script, [$company->id, $message->roomId, $person]);
        }
        AppProcess::waitUntilBlocked('room_assignment_race', 2, $processes);
    } finally {
        $owner->commit();
    }
    $results = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
        $results[] = trim($process->getOutput());
    }
    sort($results);
    expect($results)->toBe(['ok', 'rejected']);
    $source = Rooms::room($company, $message->roomId);
    expect(Rooms::message($company, $message->messageId)->room_id)->toBe($source->assigned_room_id);
});

it('další příchozí zpráva přiřazeného rozhovoru čeká na zámek cílové místnosti', function () {
    [$company] = Companies::two();
    $message = Rooms::hiddenCall($company, 'target-lock');
    $person = People::create($company, 'Jana', '+420731000111');
    CompanyActions::run($company, new AssignRoom($message->roomId, $person));
    $key = TransactionLock::key('room', "{$company->id}:person:{$person}");
    $owner = DB::connection(Connections::OWNER);
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    DB::statement("set lock_timeout = '200ms'");
    try {
        expect(fn () => Rooms::hiddenCall($company, 'target-lock'))->toThrow(QueryException::class, 'lock timeout');
    } finally {
        DB::statement('reset lock_timeout');
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
});

it('sdílený přesun zamyká obě místnosti ve stejném pořadí bez ohledu na směr', function () {
    [$company] = Companies::two();
    $a = People::create($company, 'A', '+420731000111');
    $b = People::create($company, 'B', '+420731000222');
    $roomA = Rooms::sms($company, '+420731000111')->roomId;
    $roomB = Rooms::sms($company, '+420731000222')->roomId;
    $persons = [$a, $b];
    sort($persons);
    $earlier = TransactionLock::key('room', "{$company->id}:person:{$persons[0]}");
    $later = TransactionLock::key('room', "{$company->id}:person:{$persons[1]}");
    $owner = DB::connection(Connections::OWNER);
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$later]);
    $script = <<<'CODE'
        Illuminate\Support\Facades\DB::statement("set application_name = 'room_move_order'");
        $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[1]), new Tests\Support\Rooms\MoveRoomMessages($argv[2], $argv[3]));
        echo $result->outcome->value;
        CODE;
    $from = $a === $persons[1] ? $roomA : $roomB;
    $to = $a === $persons[1] ? $roomB : $roomA;
    $process = AppProcess::start($script, [$company->id, $from, $to]);
    try {
        AppProcess::waitUntilBlocked('room_move_order', 1, [$process]);
        $locked = $owner->scalar('select pg_try_advisory_lock(hashtextextended(?, 0))', [$earlier]);
        if ($locked) {
            $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$earlier]);
        }
        expect($locked)->toBeFalse();
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$later]);
    }
    $process->wait();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
});

it('opakované přiřazení místnosti bez klíče nebere cíl před zdrojovým zámkem', function () {
    [$company] = Companies::two();
    $hidden = Rooms::hiddenCall($company, null);
    $person = People::create($company, 'Jana', '+420731000111');
    CompanyActions::run($company, new AssignRoom($hidden->roomId, $person));
    $owner = DB::connection(Connections::OWNER);
    $sourceKey = TransactionLock::key('room', "{$company->id}:room:{$hidden->roomId}");
    $targetKey = TransactionLock::key('room', "{$company->id}:person:{$person}");
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$sourceKey]);
    $script = <<<'CODE'
        Illuminate\Support\Facades\DB::statement("set application_name = 'assignment_no_deadlock'");
        $r = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[1]), new App\Domain\Rooms\Actions\AssignRoom($argv[2], $argv[3]));
        echo $r->outcome->value;
        CODE;
    $process = AppProcess::start($script, [$company->id, $hidden->roomId, $person]);
    try {
        AppProcess::waitUntilBlocked('assignment_no_deadlock', 1, [$process]);
        $free = $owner->scalar('select pg_try_advisory_lock(hashtextextended(?, 0))', [$targetKey]);
        if ($free) {
            $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$targetKey]);
        }
        expect($free)->toBeTrue();
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$sourceKey]);
    }
    $process->wait();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())->and(trim($process->getOutput()))->toBe('rejected');
});
