<?php

use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestLimit;

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->tag([TestLimit::class], RoomsServiceProvider::LIMITS);
    TestLimit::$reached = false;
});
afterEach(function () {
    TestLimit::$reached = false;
    Outbound::resetClock();
});

function queuedForLimit(): array
{
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($company, 'sms');
    $result = Outbound::send($company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    expect($result->ok())->toBeTrue();
    TestLimit::$reached = true;

    return [$company, Outbound::queued($company, $result)];
}

it('nový strop se stáhne pod svým kódem důvodu bez větve v dispečerovi', function () {
    [$company, $message] = queuedForLimit();

    Outbound::dispatch('2026-11-03 10:01');

    $withdrawn = Outbound::message($company, $message->id);
    expect($withdrawn->status)->toBe(OutboundStatus::Withdrawn)
        ->and($withdrawn->status_reason)->toBe('test_limit')
        ->and($withdrawn->limit_waiver)->toBeNull()
        ->and(Outbound::sms())->toHaveCount(0);
});

it('kód důvodu v limit_waiver promíjí jen strop se stejným jménem a po odeslání se vymaže', function (string $waiver, bool $sent) {
    [$company, $message] = queuedForLimit();
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update(['limit_waiver' => $waiver]);

    Outbound::dispatch('2026-11-03 10:01');

    $after = Outbound::message($company, $message->id);
    expect($after->status)->toBe($sent ? OutboundStatus::Sent : OutboundStatus::Withdrawn)
        ->and($after->limit_waiver)->toBeNull()
        ->and(Outbound::sms())->toHaveCount($sent ? 1 : 0);
})->with([
    'vlastní kód stropu' => ['test_limit', true],
    'kód jiného stropu' => ['initiated_limit', false],
]);
