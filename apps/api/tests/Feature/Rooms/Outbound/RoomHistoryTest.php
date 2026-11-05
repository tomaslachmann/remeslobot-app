<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;

/*
 * Historie místnosti pro model (#36, review #186 S2): zpráva, která k zákazníkovi nedošla
 * a nedojde (vrácená, stažená, neodeslaná), v historii není; čekající nese svůj stav, ať ji
 * parťák nebere jako odeslanou.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('vrácená zpráva v historii místnosti není, čekající je se stavem', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $undone = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    Outbound::undo($a, $undone->id);
    $queued = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    $next = Outbound::write($a, $customer, 'sms');

    [$timeline, $room] = CompanyContext::run($a->id, function () use ($a, $customer, $next) {
        $subject = app(RoomTurnSubject::class);
        $inputs = $subject->inputs($customer['room'], ['sms'], $customer['input']);
        $turn = new AssistantTurn((string) Str::uuid7(), $a->id, AssistantMode::Customer, RoomTurnSubject::NAME, $customer['room'], $customer['input'], $next, 'test-1', CarbonImmutable::now());

        return [app(RoomTimeline::class)->before($customer['room'], $next, 10), json_decode(Str::after($subject->describe($turn, $inputs), "\n"), true)['room']];
    });

    expect(array_column($timeline, 'id'))->toBe([$customer['input'], $queued->id])
        ->and($room['history'])->toHaveCount(2)
        ->and($room['history'][0])->not->toHaveKey('status')
        ->and($room['history'][1])->toMatchArray(['author' => 'assistant', 'status' => 'queued']);
});
