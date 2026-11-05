<?php

use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\TestTransport;

/*
 * Zpráva, kterou worker vzal k odeslání a spadl (`dispatching`), se po STALE_MINUTES prohlásí za
 * neznámou a dohledá; nikdy se nepošle znovu naslepo. Čerstvě odesílanou zprávu nechá být.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

function stuckDispatching(string $messageId, string $updatedAt): void
{
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $messageId)
        ->update(['status' => 'dispatching', 'updated_at' => $updatedAt]);
}

it('zpráva visící ve stavu odesílá se po pádu workeru: po 5 minutách neznámá, dohledá se, znovu se neposílá', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    stuckDispatching($message->id, '2026-11-03 09:01:00+00');

    Outbound::dispatch('2026-11-03 10:07');
    $unknown = Outbound::message($a, $message->id);
    Outbound::dispatch('2026-11-03 10:08');

    expect($unknown->status)->toBe(OutboundStatus::Unknown)
        ->and(TestTransport::$sent)->toBe([])
        ->and(TestTransport::$lookedUp)->toHaveCount(1);
});

it('čerstvě odesílanou zprávu job ani plánovač za neznámou neprohlásí', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    stuckDispatching($message->id, '2026-11-03 09:00:30+00');

    Outbound::at('2026-11-03 10:01');
    app(Dispatcher::class)->dispatchQueued($a->id, $message->id);
    app(Dispatcher::class)->run($a->id, $message->id);

    expect(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Dispatching)
        ->and(TestTransport::$sent)->toBe([]);
});
