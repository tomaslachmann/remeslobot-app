<?php

use App\Domain\Actions\Actor;
use App\Domain\Evals\Kinds\Turn\Background\OutboundDelivery;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Evals\Running\Isolation\Isolation;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;

/*
 * Doručení odchozích zpráv v evalu (OutboundDelivery): dispečer vezme zprávu ve chvíli, kdy by
 * odešla v produkci. Zprávu, kterou drží tiché hodiny, tedy až po jejich konci, ne po minutě
 * na vrácení.
 */

uses(CleanDatabase::class);

// Svět běhu vzniká jen nad databází evalu: testovací databáze ji tu zastoupí (jako BackgroundWorkTest).
beforeEach(fn () => config(['ai.evals.database' => DB::scalar('select current_database()')]));

afterEach(fn () => Outbound::resetClock());

it('zprávu drženou tichými hodinami doručí až po jejich konci', function () {
    Outbound::at('2026-11-03 20:00');
    $world = app(TurnWorlds::class)->create('Hájek instalatérství');
    $world->receive('sms', '+420731000111', 'Dobrý den, kolik stojí výměna baterie?');
    $queued = app(CustomerOutbox::class)->send(Actor::assistant($world->companyId), $world->subject()->id(), new MessageTemplates([new ReminderTemplate])->render(ReminderTemplate::NAME), InitiatedBy::Assistant, null, 'test:'.Str::uuid7());
    $id = (string) ($queued->data['message_id'] ?? '');
    $held = $world->read(fn () => RoomMessage::query()->findOrFail($id));

    $moved = app(Isolation::class)->during(fn () => app(OutboundDelivery::class)->deliver($world));
    $sent = $world->read(fn () => RoomMessage::query()->findOrFail($id));

    expect(Outbound::zulu($held->held_until))->toBe('2026-11-04 07:00')
        ->and($moved)->toBe(1)
        ->and($sent->status)->toBe(OutboundStatus::Sent)
        // Převzetí i odeslání proběhlo v čase konce tichých hodin, ne v 20:01 po okně na vrácení.
        ->and(Outbound::zulu($sent->updated_at))->toBe('2026-11-04 07:00');
});
