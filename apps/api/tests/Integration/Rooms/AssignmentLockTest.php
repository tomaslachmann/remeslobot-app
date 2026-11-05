<?php

use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CistaDatabaze;
use Tests\Support\CompanyActions;
use Tests\Support\Firmy;
use Tests\Support\People;
use Tests\Support\Rooms;

uses(CistaDatabaze::class);

it('přiřazení a další zprávy téhož rozhovoru používají stejný zámek', function () {
    [$company] = Firmy::dve();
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
    [$company] = Firmy::dve();
    $person = People::create($company, 'Jana', '+420731000111');
    $one = Rooms::sms($company, '+420731000111', 'jedna');
    $two = Rooms::hiddenCall($company, 'call-2', 'dva');
    $three = Rooms::hiddenCall($company, 'call-2', 'tři');
    DB::connection(Connections::OWNER)->table('room_messages')->whereIn('id', [$one->messageId, $two->messageId, $three->messageId])
        ->update(['created_at' => '2026-01-01 10:00:00+00']);
    $result = CompanyActions::run($company, new AssignRoom($two->roomId, $person));
    $expected = [$one->messageId, $two->messageId, $three->messageId];
    sort($expected);
    $actual = CompanyContext::run($company->id, fn () => array_map(
        fn ($message) => $message->id,
        app(RoomTimeline::class)->history($result->data['room_id'], null, null, 20),
    ));
    expect($actual)->toBe($expected);
});
