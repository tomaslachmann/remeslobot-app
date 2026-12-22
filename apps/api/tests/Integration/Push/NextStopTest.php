<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Users\Actions\RegisterDevice;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Users\SignIns;

/*
 * Další zastávka na zamčené obrazovce (#495): telefon člena dostane z kalendáře jednu změnu, když skončí termín,
 * přesune se nebo žádný další není, a po 8 hodinách se živá aktivita spustí znovu. Poskytovatelé APNs a FCM jsou fake.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    config([
        'push.apns' => ['host' => 'https://apns.test', 'topic' => 'cz.remeslobot.app', 'authorization' => 'bearer jwt'],
        'push.fcm' => ['host' => 'https://fcm.test', 'project' => 'remeslobot', 'authorization' => 'Bearer oauth'],
    ]);
    $this->apnsStatus = 200;
    Http::fake([
        'apns.test/*' => fn () => Http::response('', $this->apnsStatus),
        'fcm.test/*' => Http::response(['name' => 'm'], 200),
    ]);
    // Pondělí.
    $this->travelTo(Appointments::at('2027-03-01 07:00'));
    $this->scene = Appointments::scene();
});

/** @param array<string, string|null> $live */
function stopDevice(object $test, string $platform, ?string $pushToken = null, array $live = [], ?string $id = null): string
{
    $id ??= (string) Str::uuid7();
    app(Actions::class)->run(Actor::user($test->scene->workerId), new RegisterDevice($id, $platform, $pushToken, liveActivity: $live), 'device-'.Str::uuid7());

    return $id;
}

function storedDevice(string $id): object
{
    return DB::connection(Connections::OWNER)->table('devices')->where('id', $id)->first();
}

/** Jedno spuštění plánovače; vrátí, co po něm odešlo. */
function syncStops(): array
{
    $before = Http::recorded()->count();
    Artisan::call('push:next-stop');

    return Http::recorded()->slice($before)->map(fn (array $pair): Request => $pair[0])->values()->all();
}

/** @return array{string, string, array<string, string>} token, událost a fakta zastávky */
function liveRequest(Request $request): array
{
    /** @var array{aps: array{event: string, content-state: array{name: string, props: string}}} $body */
    $body = $request->data();

    return [basename($request->url()), $body['aps']['event'], json_decode($body['aps']['content-state']['props'], true)];
}

it('iPhone: aktivitu spustí server jednou a po konci termínu pošle jednu změnu, po posledním ji ukončí', function () {
    $first = $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $second = $this->scene->otherCustomer()->agreed(Appointments::slot('2027-03-01 11:00'));
    $device = stopDevice($this, 'ios', live: ['live_activity_start_token' => 'start-1']);

    $sent = syncStops();

    expect($sent)->toHaveCount(1);
    [$token, $event, $stop] = liveRequest($sent[0]);
    expect([$token, $event, $stop['appointment_id'], $stop['starts_at']])->toBe(['start-1', 'start', $first, '2027-03-01T09:00:00+01:00'])
        ->and($sent[0]->header('apns-push-type'))->toBe(['liveactivity'])
        ->and($sent[0]->header('apns-topic'))->toBe(['cz.remeslobot.app.push-type.liveactivity'])
        ->and($sent[0]['aps']['attributes-type'])->toBe('LiveActivityAttributes')
        ->and($sent[0]['aps']['input-push-token'])->toBe(1)
        ->and($sent[0]['aps']['alert']['title'])->toBe('Další zastávka')
        ->and($sent[0]['aps']['alert']['body'])->toStartWith('09:00 · ')
        ->and(syncStops())->toBe([]);

    stopDevice($this, 'ios', live: ['live_activity_token' => 'live-1'], id: $device);
    $this->travelTo(Appointments::at('2027-03-01 09:59'));
    expect(syncStops())->toBe([]);

    $this->travelTo(Appointments::at('2027-03-01 10:00'));
    $sent = syncStops();
    expect($sent)->toHaveCount(1);
    [$token, $event, $stop] = liveRequest($sent[0]);
    expect([$token, $event, $stop['appointment_id']])->toBe(['live-1', 'update', $second])
        ->and(syncStops())->toBe([]);

    $this->travelTo(Appointments::at('2027-03-01 12:00'));
    $sent = syncStops();
    expect($sent)->toHaveCount(1)
        ->and(array_slice(liveRequest($sent[0]), 0, 2))->toBe(['live-1', 'end'])
        ->and($sent[0]['aps']['dismissal-date'])->toBe(CarbonImmutable::now()->getTimestamp())
        ->and(storedDevice($device)->live_activity_token)->toBeNull()
        ->and(storedDevice($device)->live_activity_started_at)->toBeNull()
        ->and(syncStops())->toBe([]);
});

it('přesun se pošle jednou, až když ho zákazník potvrdí', function () {
    $id = $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    stopDevice($this, 'ios', live: ['live_activity_token' => 'live-1']);
    expect(syncStops())->toHaveCount(1);

    $moved = Appointments::id($this->scene->propose($this->scene->tradesman(), $id, Appointments::slot('2027-03-01 13:00')));
    expect(syncStops())->toBe([]);

    Appointments::ok($this->scene->confirm($this->scene->customer(), $moved));
    $sent = syncStops();

    expect($sent)->toHaveCount(1)
        ->and(liveRequest($sent[0])[2]['starts_at'])->toBe('2027-03-01T13:00:00+01:00')
        ->and(syncStops())->toBe([]);
});

it('nabídka, kterou zákazník nepotvrdil, ani zítřejší termín zastávkou nejsou', function () {
    $this->scene->held($this->scene->tradesman(), Appointments::slot('2027-03-01 09:00'));
    $this->scene->otherCustomer()->agreed(Appointments::slot('2027-03-02 09:00'));
    stopDevice($this, 'ios', live: ['live_activity_start_token' => 'start-1']);
    stopDevice($this, 'android', 'fcm-1');

    expect(syncStops())->toBe([]);
});

it('po 8 hodinách starou aktivitu ukončí a spustí novou', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 15:00'));
    $device = stopDevice($this, 'ios', live: ['live_activity_start_token' => 'start-1']);
    expect(syncStops())->toHaveCount(1);
    stopDevice($this, 'ios', live: ['live_activity_token' => 'live-1'], id: $device);

    $this->travelTo(Appointments::at('2027-03-01 14:59'));
    expect(syncStops())->toBe([]);

    $this->travelTo(Appointments::at('2027-03-01 15:00'));
    $sent = syncStops();

    expect(array_map(fn (Request $request) => array_slice(liveRequest($request), 0, 2), $sent))->toBe([['live-1', 'end'], ['start-1', 'start']])
        ->and(storedDevice($device)->live_activity_token)->toBeNull()
        ->and(CarbonImmutable::parse(storedDevice($device)->live_activity_started_at)->equalTo(Appointments::at('2027-03-01 15:00')))->toBeTrue()
        ->and(syncStops())->toBe([]);
});

it('v noci telefon nerozsvítí, pošle až po konci noční zdi', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    stopDevice($this, 'ios', live: ['live_activity_start_token' => 'start-1']);

    $this->travelTo(Appointments::at('2027-03-01 05:59'));
    expect(syncStops())->toBe([]);

    $this->travelTo(Appointments::at('2027-03-01 06:00'));
    expect(syncStops())->toHaveCount(1);
});

it('zavřenou aktivitu (410) znovu nespustí dřív než po 8 hodinách', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 15:00'));
    $device = stopDevice($this, 'ios', live: ['live_activity_token' => 'live-1', 'live_activity_start_token' => 'start-1']);
    $this->apnsStatus = 410;
    expect(syncStops())->toHaveCount(1)
        ->and(storedDevice($device)->live_activity_token)->toBeNull();

    $this->apnsStatus = 200;
    expect(syncStops())->toBe([]);
});

it('neúspěšné odeslání zkusí příště znovu', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    stopDevice($this, 'ios', live: ['live_activity_token' => 'live-1']);
    $this->apnsStatus = 503;
    expect(syncStops())->toHaveCount(1);

    $this->apnsStatus = 200;
    expect(syncStops())->toHaveCount(1)
        ->and(syncStops())->toBe([]);
});

it('Android: datová zpráva pro trvalou notifikaci jednou a po posledním termínu zpráva, která ji ruší', function () {
    $id = $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    stopDevice($this, 'android', 'fcm-1');

    $sent = syncStops();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]['message']['token'])->toBe('fcm-1')
        ->and($sent[0]['message']['data']['type'])->toBe('next_stop')
        ->and($sent[0]['message']['data']['appointment_id'])->toBe($id)
        ->and($sent[0]['message'])->not->toHaveKey('notification')
        ->and(syncStops())->toBe([]);

    $this->travelTo(Appointments::at('2027-03-01 10:00'));
    $sent = syncStops();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]['message']['data'])->toBe(['type' => 'next_stop'])
        ->and(syncStops())->toBe([]);
});

it('telefon pošle tokeny živé aktivity přes API; bez pole se nemění a spolu s podpisovým klíčem nejdou', function () {
    $signed = SignIns::device();
    $token = (string) SignIns::phone($this, SignIns::freshPhone(), device: $signed)->json('token');
    $device = $signed['id'];
    $put = fn (array $body) => $this->withToken($token)->putJson("/api/devices/{$device}", ['platform' => 'ios', 'push_token' => null, ...$body], IdempotencyKey::header());

    $put(['live_activity_token' => 'live-1', 'live_activity_start_token' => 'start-1'])->assertOk();
    $put([])->assertOk();
    expect([storedDevice($device)->live_activity_token, storedDevice($device)->live_activity_start_token])->toBe(['live-1', 'start-1'])
        ->and(storedDevice($device)->live_activity_started_at)->not->toBeNull();

    $put(['live_activity_token' => null])->assertOk();
    expect(storedDevice($device)->live_activity_started_at)->toBeNull()
        ->and(storedDevice($device)->live_activity_start_token)->toBe('start-1');

    $put(['live_activity_token' => 'live-2', 'signing_public_key' => 'x'])->assertStatus(422);
});
