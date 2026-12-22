<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Users\Actions\RegisterDevice;
use App\Domain\Users\Actions\SignOutDevice;
use App\Models\User;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Users\SignIns;

/*
 * Další zastávka na zamčené obrazovce (#495): telefon člena dostane z kalendáře jednu změnu, když skončí termín,
 * přesune se nebo žádný další není, a před 8hodinovým limitem iOS se živá aktivita spustí znovu. Poskytovatelé APNs a FCM jsou fake.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    config([
        'push.apns' => ['host' => 'https://apns.test', 'topic' => 'cz.remeslobot.app', 'authorization' => 'bearer jwt'],
        'push.fcm' => ['host' => 'https://fcm.test', 'project' => 'remeslobot', 'authorization' => 'Bearer oauth'],
    ]);
    $this->apnsStatus = 200;
    // Co se stane během odesílání na token.
    $this->onApns = fn (string $token) => null;
    Http::fake([
        'apns.test/*' => function (Request $request) {
            ($this->onApns)(basename($request->url()));

            return Http::response('', $this->apnsStatus);
        },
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
        ->and($sent[0]['aps']['stale-date'])->toBe(Appointments::at('2027-03-01 10:00')->getTimestamp())
        ->and($sent[0]->header('apns-expiration'))->toBe([(string) Appointments::at('2027-03-01 10:00')->getTimestamp()])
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

it('zrušený termín zastávkou být přestane', function () {
    $first = $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $second = $this->scene->otherCustomer()->agreed(Appointments::slot('2027-03-01 11:00'));
    stopDevice($this, 'ios', live: ['live_activity_token' => 'live-1']);
    expect(liveRequest(syncStops()[0])[2]['appointment_id'])->toBe($first);

    Appointments::ok($this->scene->cancel($this->scene->tradesman(), $first));
    $sent = syncStops();

    expect($sent)->toHaveCount(1)
        ->and(liveRequest($sent[0])[2]['appointment_id'])->toBe($second);
});

it('před 8hodinovým limitem iOS starou aktivitu ukončí a spustí novou', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 15:00'));
    $device = stopDevice($this, 'ios', live: ['live_activity_start_token' => 'start-1']);
    expect(syncStops())->toHaveCount(1);
    stopDevice($this, 'ios', live: ['live_activity_token' => 'live-1'], id: $device);

    $this->travelTo(Appointments::at('2027-03-01 14:44'));
    expect(syncStops())->toBe([]);

    $this->travelTo(Appointments::at('2027-03-01 14:45'));
    $sent = syncStops();

    expect(array_map(fn (Request $request) => array_slice(liveRequest($request), 0, 2), $sent))->toBe([['live-1', 'end'], ['start-1', 'start']])
        ->and(storedDevice($device)->live_activity_token)->toBeNull()
        ->and(CarbonImmutable::parse(storedDevice($device)->live_activity_started_at)->equalTo(Appointments::at('2027-03-01 14:45')))->toBeTrue()
        ->and(syncStops())->toBe([]);
});

it('aktivitu, kterou server nemá čím obnovit, před limitem aspoň ukončí', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 15:00'));
    stopDevice($this, 'ios', live: ['live_activity_token' => 'live-1']);
    expect(syncStops())->toHaveCount(1);

    $this->travelTo(Appointments::at('2027-03-01 14:45'));
    $sent = syncStops();

    expect($sent)->toHaveCount(1)
        ->and(array_slice(liveRequest($sent[0]), 0, 2))->toBe(['live-1', 'end'])
        ->and(syncStops())->toBe([]);
});

it('rozdělaná večerní návštěva zůstane zastávkou do konce a časný termín je vidět před začátkem', function () {
    $evening = $this->scene->agreed(Appointments::slot('2027-03-01 21:30', 90));
    $early = $this->scene->otherCustomer()->agreed(Appointments::slot('2027-03-02 05:30'));
    $this->travelTo(Appointments::at('2027-03-01 21:59'));
    stopDevice($this, 'ios', live: ['live_activity_token' => 'live-1']);
    expect(liveRequest(syncStops()[0])[2]['appointment_id'])->toBe($evening);
    $this->travelTo(Appointments::at('2027-03-01 22:30'));
    expect(syncStops())->toBe([]);

    stopDevice($this, 'android', 'fcm-1');
    $this->travelTo(Appointments::at('2027-03-02 05:00'));
    $android = array_values(array_filter(syncStops(), fn (Request $request) => str_contains($request->url(), 'fcm.test')));
    expect($android[0]['message']['data']['appointment_id'])->toBe($early);
});

it('zavřenou aktivitu server hned nespustí znovu, ať to ohlásí APNs (410), nebo aplikace', function (bool $reported) {
    $this->scene->agreed(Appointments::slot('2027-03-01 15:00'));
    $device = stopDevice($this, 'ios', live: ['live_activity_token' => 'live-1', 'live_activity_start_token' => 'start-1']);
    $this->apnsStatus = $reported ? 200 : 410;
    expect(syncStops())->toHaveCount(1);
    if ($reported) {
        stopDevice($this, 'ios', live: ['live_activity_token' => null], id: $device);
    }
    expect(storedDevice($device)->live_activity_token)->toBeNull();

    $this->apnsStatus = 200;
    expect(syncStops())->toBe([]);
    $this->travelTo(Appointments::at('2027-03-01 14:44'));
    expect(syncStops())->toBe([]);

    $this->travelTo(Appointments::at('2027-03-01 14:45'));
    expect(array_map(fn (Request $request) => array_slice(liveRequest($request), 0, 2), syncStops()))->toBe([['start-1', 'start']]);
})->with(['APNs' => false, 'aplikace' => true]);

it('nezdařené spuštění opakuje s odstupem, aby na telefonu nevzniklo víc aktivit', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    stopDevice($this, 'ios', live: ['live_activity_start_token' => 'start-1']);
    $this->apnsStatus = 503;
    expect(syncStops())->toHaveCount(1);

    $this->apnsStatus = 200;
    $this->travelTo(Appointments::at('2027-03-01 07:04'));
    expect(syncStops())->toBe([]);
    $this->travelTo(Appointments::at('2027-03-01 07:06'));
    expect(syncStops())->toHaveCount(1)
        ->and(syncStops())->toBe([]);
});

it('token zaregistrovaný během odesílání se nepřepíše a zastávku dostane příště', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $device = stopDevice($this, 'ios', live: ['live_activity_token' => 'live-1']);
    $this->onApns = function (string $token) use ($device) {
        if ($token === 'live-1') {
            stopDevice($this, 'ios', live: ['live_activity_token' => 'live-2'], id: $device);
        }
    };

    expect(liveRequest(syncStops()[0])[0])->toBe('live-1')
        ->and(storedDevice($device)->live_activity_token)->toBe('live-2');
    $sent = syncStops();

    expect($sent)->toHaveCount(1)
        ->and(array_slice(liveRequest($sent[0]), 0, 2))->toBe(['live-2', 'update'])
        ->and(syncStops())->toBe([]);
});

it('člen dvou firem má jednu zastávku, tu nejbližší z obou', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 11:00'));
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, (new User)->forceFill(['id' => $this->scene->workerId]));
    $nearest = Appointments::scene($other, '603111222', $this->scene->workerId)->agreed(Appointments::slot('2027-03-01 09:00'));
    stopDevice($this, 'ios', live: ['live_activity_start_token' => 'start-1']);

    $sent = syncStops();

    expect($sent)->toHaveCount(1)
        ->and(liveRequest($sent[0])[2]['appointment_id'])->toBe($nearest);
});

it('kdo ve firmě není aktivní, zastávku nedostane', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    stopDevice($this, 'ios', live: ['live_activity_start_token' => 'start-1']);
    DB::connection(Connections::OWNER)->table('memberships')->where('user_id', $this->scene->workerId)->update(['state' => 'pending']);

    expect(syncStops())->toBe([]);
});

it('vadné zařízení nezastaví ostatní a jeho token se nedostane do logu', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    stopDevice($this, 'ios', live: ['live_activity_start_token' => 'start-bad']);
    stopDevice($this, 'ios', live: ['live_activity_start_token' => 'start-ok']);
    $this->onApns = fn (string $token) => $token === 'start-bad' ? throw new RuntimeException("Vadný token {$token}") : null;
    Log::spy();

    $sent = syncStops();

    expect(array_map(fn (Request $request) => liveRequest($request)[0], $sent))->toContain('start-ok');
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context['exception'] === RuntimeException::class
        && ! str_contains($message.json_encode($context), 'start-bad'));
    Log::shouldNotHaveReceived('error');
});

it('při výpadku poskytovatele běh včas skončí a zbytek členů dostane další', function () {
    $other = Appointments::scene(Companies::create('Novák instalace'), '603111222');
    foreach (['start-1' => $this->scene, 'start-2' => $other] as $token => $scene) {
        $scene->agreed(Appointments::slot('2027-03-01 09:00'));
        stopDevice((object) ['scene' => $scene], 'ios', live: ['live_activity_start_token' => $token]);
    }
    $this->onApns = fn (string $token) => $this->travelTo(Appointments::at('2027-03-01 07:03'));

    $first = syncStops();
    $this->onApns = fn (string $token) => null;
    $second = syncStops();

    expect([count($first), count($second)])->toBe([1, 1])
        ->and([liveRequest($first[0])[0], liveRequest($second[0])[0]])->toEqualCanonicalizing(['start-1', 'start-2']);
});

it('bez klíčů poskytovatelů nic neodejde a nic se nezapíše', function () {
    config(['push.apns.authorization' => null, 'push.fcm.authorization' => null]);
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $devices = [stopDevice($this, 'ios', live: ['live_activity_start_token' => 'start-1']), stopDevice($this, 'android', 'fcm-1')];
    $before = array_map(storedDevice(...), $devices);

    expect(syncStops())->toBe([])
        ->and(array_map(storedDevice(...), $devices))->toEqual($before);
});

it('dlouhé údaje zakázky se zkrátí, aby se zpráva vešla do 4 KB', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $long = str_repeat('ř', 1000);
    DB::connection(Connections::OWNER)->table('jobs')->where('id', $this->scene->jobId)->update(['job_site_address' => $long]);
    DB::connection(Connections::OWNER)->table('persons')->where('id', $this->scene->customerId)->update(['display_name' => str_repeat('ř', 255)]);
    stopDevice($this, 'ios', live: ['live_activity_start_token' => 'start-1']);

    [$request] = syncStops();

    expect(strlen($request->body()))->toBeLessThanOrEqual(4096)
        ->and(liveRequest($request)[2]['place'])->toEndWith('ř…');
});

it('odhlášený telefon nenechá zákazníka na zamčené obrazovce', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $ios = stopDevice($this, 'ios', live: ['live_activity_token' => 'live-1']);
    $android = stopDevice($this, 'android', 'fcm-1');
    $idle = stopDevice($this, 'android', 'fcm-2');
    expect(syncStops())->toHaveCount(3);
    DB::connection(Connections::OWNER)->table('devices')->where('id', $idle)->update(['next_stop_sent' => null]);

    $before = Http::recorded()->count();
    foreach ([$ios, $android, $idle] as $device) {
        app(Actions::class)->run(Actor::user($this->scene->workerId), new SignOutDevice($device));
    }
    $sent = Http::recorded()->slice($before)->map(fn (array $pair): Request => $pair[0])->values()->all();

    expect($sent)->toHaveCount(2)
        ->and(liveRequest($sent[0]))->toBe(['live-1', 'end', []])
        ->and($sent[1]['message']['token'])->toBe('fcm-1')
        ->and($sent[1]['message']['data'])->toBe(['type' => 'next_stop'])
        ->and(syncStops())->toBe([]);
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

it('Android: po přeinstalaci (nový push token) dostane zastávku znovu, stejný token nic nepošle', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $device = stopDevice($this, 'android', 'fcm-1');
    expect(syncStops())->toHaveCount(1);

    stopDevice($this, 'android', 'fcm-1', id: $device);
    expect(syncStops())->toBe([]);

    stopDevice($this, 'android', 'fcm-2', id: $device);
    $sent = syncStops();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['message']['token'])->toBe('fcm-2');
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
    expect(storedDevice($device)->live_activity_token)->toBeNull()
        ->and(storedDevice($device)->live_activity_started_at)->not->toBeNull()
        ->and(storedDevice($device)->live_activity_start_token)->toBe('start-1');

    $put(['live_activity_token' => 'live-2', 'signing_public_key' => 'x'])->assertStatus(422);
});
