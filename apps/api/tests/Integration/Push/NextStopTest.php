<?php

use App\Domain\AccessGrants\Actions\RevokeAccess;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Users\Actions\SignOutDevice;
use App\Models\User;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Push\NextStops;
use Tests\Support\Push\NotificationsGrant;
use Tests\Support\Users\SignIns;

/*
 * Další zastávka na zamčené obrazovce (#495): telefon člena dostane z kalendáře jednu změnu, když skončí termín,
 * přesune se nebo žádný další není. Živou aktivitu iPhonu (obnova, zavření, ukončení) zkouší LiveActivityTest. Poskytovatelé
 * APNs a FCM jsou fake. Zastávka na Androidu jde na token oznámení, takže potřebuje přístup k oznámením (#304).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    // Pondělí.
    $this->travelTo(Appointments::at('2027-03-01 07:00'));
    $this->scene = Appointments::scene();
    $this->phones = new NextStops($this->scene->workerId);
});

it('iPhone: aktivitu spustí server jednou a po konci termínu pošle jednu změnu, po posledním ji ukončí', function () {
    $first = $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $second = $this->scene->otherCustomer()->agreed(Appointments::slot('2027-03-01 11:00'));
    $device = $this->phones->device('ios', live: ['live_activity_start_token' => 'start-1']);

    $sent = NextStops::sync();

    expect($sent)->toHaveCount(1);
    [$token, $event, $stop] = NextStops::live($sent[0]);
    expect([$token, $event, $stop['appointment_id'], $stop['starts_at']])->toBe(['start-1', 'start', $first, '2027-03-01T09:00:00+01:00'])
        ->and($sent[0]->header('apns-push-type'))->toBe(['liveactivity'])
        ->and($sent[0]->header('apns-topic'))->toBe(['cz.remeslobot.app.push-type.liveactivity'])
        ->and($sent[0]['aps']['attributes-type'])->toBe('LiveActivityAttributes')
        ->and($sent[0]['aps']['input-push-token'])->toBe(1)
        ->and($sent[0]['aps']['alert']['title'])->toBe('Další zastávka')
        ->and($sent[0]['aps']['alert']['body'])->toStartWith('09:00 · ')
        ->and($sent[0]['aps']['stale-date'])->toBe(Appointments::at('2027-03-01 10:00')->getTimestamp())
        ->and($sent[0]->header('apns-expiration'))->toBe([(string) Appointments::at('2027-03-01 10:00')->getTimestamp()])
        ->and(NextStops::sync())->toBe([]);

    $this->phones->device('ios', live: ['live_activity_token' => 'live-1'], id: $device);
    $this->travelTo(Appointments::at('2027-03-01 09:59'));
    expect(NextStops::sync())->toBe([]);

    $this->travelTo(Appointments::at('2027-03-01 10:00'));
    $sent = NextStops::sync();
    expect($sent)->toHaveCount(1);
    [$token, $event, $stop] = NextStops::live($sent[0]);
    expect([$token, $event, $stop['appointment_id']])->toBe(['live-1', 'update', $second])
        ->and(NextStops::sync())->toBe([]);

    $this->travelTo(Appointments::at('2027-03-01 12:00'));
    $sent = NextStops::sync();
    expect($sent)->toHaveCount(1)
        ->and(array_slice(NextStops::live($sent[0]), 0, 2))->toBe(['live-1', 'end'])
        ->and($sent[0]['aps']['dismissal-date'])->toBe(CarbonImmutable::now()->getTimestamp())
        ->and(NextStops::stored($device)->live_activity_token)->toBeNull()
        ->and(NextStops::stored($device)->live_activity_started_at)->toBeNull()
        ->and(NextStops::sync())->toBe([]);
});

it('přesun se pošle jednou, až když ho zákazník potvrdí', function () {
    $id = $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $this->phones->device('ios', live: ['live_activity_token' => 'live-1']);
    expect(NextStops::sync())->toHaveCount(1);

    $moved = Appointments::id($this->scene->propose($this->scene->tradesman(), $id, Appointments::slot('2027-03-01 13:00')));
    expect(NextStops::sync())->toBe([]);

    Appointments::ok($this->scene->confirm($this->scene->customer(), $moved));
    $sent = NextStops::sync();

    expect($sent)->toHaveCount(1)
        ->and(NextStops::live($sent[0])[2]['starts_at'])->toBe('2027-03-01T13:00:00+01:00')
        ->and(NextStops::sync())->toBe([]);
});

it('nabídka, kterou zákazník nepotvrdil, ani zítřejší termín zastávkou nejsou', function () {
    NotificationsGrant::give($this->scene->company->id, $this->scene->workerId);
    $this->scene->held($this->scene->tradesman(), Appointments::slot('2027-03-01 09:00'));
    $this->scene->otherCustomer()->agreed(Appointments::slot('2027-03-02 09:00'));
    $this->phones->device('ios', live: ['live_activity_start_token' => 'start-1']);
    $this->phones->device('android', 'fcm-1');

    expect(NextStops::sync())->toBe([]);
});

it('zrušený termín zastávkou být přestane', function () {
    $first = $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $second = $this->scene->otherCustomer()->agreed(Appointments::slot('2027-03-01 11:00'));
    $this->phones->device('ios', live: ['live_activity_token' => 'live-1']);
    expect(NextStops::live(NextStops::sync()[0])[2]['appointment_id'])->toBe($first);

    Appointments::ok($this->scene->cancel($this->scene->tradesman(), $first));
    $sent = NextStops::sync();

    expect($sent)->toHaveCount(1)
        ->and(NextStops::live($sent[0])[2]['appointment_id'])->toBe($second);
});

it('v noci se nová zastávka neukáže, první zastávka dne přijde v 6:00 (22. 12. 2026)', function (string $platform, array $live) {
    NotificationsGrant::give($this->scene->company->id, $this->scene->workerId);
    $early = $this->scene->agreed(Appointments::slot('2027-03-02 05:30'));
    $this->phones->device($platform, 'push-1', $live);

    foreach (['2027-03-02 00:00', '2027-03-02 05:30', '2027-03-02 05:59'] as $night) {
        $this->travelTo(Appointments::at($night));
        expect(NextStops::sync())->toBe([]);
    }
    $this->travelTo(Appointments::at('2027-03-02 06:00'));
    $sent = NextStops::sync();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->body())->toContain($early)
        ->and(NextStops::sync())->toBe([]);
})->with(['iPhone' => ['ios', ['live_activity_start_token' => 'start-1']], 'Android' => ['android', []]]);

it('rozdělaná večerní návštěva zůstane do konce a zastávka, která by přišla po ní v noci, se neukáže', function () {
    NotificationsGrant::give($this->scene->company->id, $this->scene->workerId);
    $evening = $this->scene->agreed(Appointments::slot('2027-03-01 21:00', 90));
    $this->scene->otherCustomer()->agreed(Appointments::slot('2027-03-01 23:00'));
    $this->travelTo(Appointments::at('2027-03-01 21:59'));
    $this->phones->device('ios', live: ['live_activity_token' => 'live-1']);
    expect(NextStops::live(NextStops::sync()[0])[2]['appointment_id'])->toBe($evening);

    $this->travelTo(Appointments::at('2027-03-01 22:29'));
    expect(NextStops::sync())->toBe([]);
    // I telefon, který se přihlásí až v noci, rozdělanou návštěvu ukáže.
    $this->phones->device('android', 'fcm-1');
    expect(NextStops::sync()[0]['message']['data']['appointment_id'])->toBe($evening);

    $this->travelTo(Appointments::at('2027-03-01 22:30'));
    $sent = NextStops::sync();
    expect($sent)->toHaveCount(2)
        ->and(collect($sent)->contains(fn (Request $request) => ($request['message']['data'] ?? null) === ['type' => 'next_stop']))->toBeTrue()
        ->and(collect($sent)->contains(fn (Request $request) => ($request['aps']['event'] ?? null) === 'end'))->toBeTrue();
    $this->travelTo(Appointments::at('2027-03-01 23:10'));
    expect(NextStops::sync())->toBe([]);
});

it('noční zastávka, kterou telefon ukazuje od večera, ve 22:00 nezmizí', function () {
    NotificationsGrant::give($this->scene->company->id, $this->scene->workerId);
    $this->scene->agreed(Appointments::slot('2027-03-01 22:30'));
    $this->travelTo(Appointments::at('2027-03-01 21:59'));
    $this->phones->device('ios', live: ['live_activity_token' => 'live-1']);
    $this->phones->device('android', 'fcm-1');
    expect(NextStops::sync())->toHaveCount(2);

    $this->travelTo(Appointments::at('2027-03-01 22:00'));
    expect(NextStops::sync())->toBe([]);
    $this->travelTo(Appointments::at('2027-03-01 23:30'));
    expect(NextStops::sync())->toHaveCount(2);
});

it('člen dvou firem má jednu zastávku, tu nejbližší z obou', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 11:00'));
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, (new User)->forceFill(['id' => $this->scene->workerId]));
    $nearest = Appointments::scene($other, '603111222', $this->scene->workerId)->agreed(Appointments::slot('2027-03-01 09:00'));
    $this->phones->device('ios', live: ['live_activity_start_token' => 'start-1']);

    $sent = NextStops::sync();

    expect($sent)->toHaveCount(1)
        ->and(NextStops::live($sent[0])[2]['appointment_id'])->toBe($nearest);
});

it('kdo ve firmě není aktivní, zastávku nedostane', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $this->phones->device('ios', live: ['live_activity_start_token' => 'start-1']);
    DB::connection(Connections::OWNER)->table('memberships')->where('user_id', $this->scene->workerId)->update(['state' => 'pending']);

    expect(NextStops::sync())->toBe([]);
});

it('vadné zařízení nezastaví ostatní a jeho token se nedostane do logu', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    // Vadné je první na řadě: pořadí je podle ID.
    [$first, $last] = ['00000000-0000-7000-8000-000000000001', 'ffffffff-ffff-7fff-bfff-ffffffffffff'];
    $this->phones->device('ios', live: ['live_activity_start_token' => 'start-bad'], id: $first);
    $this->phones->device('ios', live: ['live_activity_start_token' => 'start-ok'], id: $last);
    $this->phones->apns = fn (string $token) => $token === 'start-bad' ? throw new RuntimeException("Vadný token {$token}") : 200;
    Log::spy();

    $sent = NextStops::sync();

    expect(array_map(fn (Request $request) => NextStops::live($request)[0], $sent))->toContain('start-ok');
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context['exception'] === RuntimeException::class
        && ! str_contains($message.json_encode($context), 'start-bad'));
    Log::shouldNotHaveReceived('error');
});

it('při výpadku poskytovatele běh včas skončí a zbytek členů dostane další', function () {
    $other = Appointments::scene(Companies::create('Novák instalace'), '603111222');
    foreach (['start-1' => $this->scene, 'start-2' => $other] as $token => $scene) {
        $scene->agreed(Appointments::slot('2027-03-01 09:00'));
        $this->phones->device('ios', live: ['live_activity_start_token' => $token], userId: $scene->workerId);
    }
    $this->phones->apns = function (string $token): int {
        $this->travelTo(Appointments::at('2027-03-01 07:03'));

        return 200;
    };

    $first = NextStops::sync();
    $this->phones->apns = fn (string $token) => 200;
    $second = NextStops::sync();

    expect([count($first), count($second)])->toBe([1, 1])
        ->and([NextStops::live($first[0])[0], NextStops::live($second[0])[0]])->toEqualCanonicalizing(['start-1', 'start-2']);
});

it('bez klíčů poskytovatelů nic neodejde a nic se nezapíše', function () {
    NotificationsGrant::give($this->scene->company->id, $this->scene->workerId);
    config(['push.apns.authorization' => null, 'push.fcm.authorization' => null]);
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $devices = [$this->phones->device('ios', live: ['live_activity_start_token' => 'start-1']), $this->phones->device('android', 'fcm-1')];
    $before = array_map(NextStops::stored(...), $devices);

    expect(NextStops::sync())->toBe([])
        ->and(array_map(NextStops::stored(...), $devices))->toEqual($before);
});

it('dlouhé údaje zakázky se zkrátí, aby se zpráva vešla do 4 KB', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $long = str_repeat('ř', 1000);
    DB::connection(Connections::OWNER)->table('jobs')->where('id', $this->scene->jobId)->update(['job_site_address' => $long]);
    DB::connection(Connections::OWNER)->table('persons')->where('id', $this->scene->customerId)->update(['display_name' => str_repeat('ř', 255)]);
    $this->phones->device('ios', live: ['live_activity_start_token' => 'start-1']);

    [$request] = NextStops::sync();

    expect(strlen($request->body()))->toBeLessThanOrEqual(4096)
        ->and(NextStops::live($request)[2]['place'])->toEndWith('ř…');
});

it('odhlášený telefon nenechá zákazníka na zamčené obrazovce', function () {
    NotificationsGrant::give($this->scene->company->id, $this->scene->workerId);
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $ios = $this->phones->device('ios', live: ['live_activity_token' => 'live-1']);
    $android = $this->phones->device('android', 'fcm-1');
    $idle = $this->phones->device('android', 'fcm-2');
    expect(NextStops::sync())->toHaveCount(3);
    DB::connection(Connections::OWNER)->table('devices')->where('id', $idle)->update(['next_stop_sent' => null]);

    $sent = NextStops::sentDuring(function () use ($ios, $android, $idle) {
        foreach ([$ios, $android, $idle] as $device) {
            app(Actions::class)->run(Actor::user($this->scene->workerId), new SignOutDevice($device));
        }
    });

    expect($sent)->toHaveCount(2)
        ->and(NextStops::live($sent[0]))->toBe(['live-1', 'end', []])
        ->and($sent[1]['message']['token'])->toBe('fcm-1')
        ->and($sent[1]['message']['data'])->toBe(['type' => 'next_stop'])
        ->and(NextStops::sync())->toBe([]);
});

it('neúspěšné odeslání zkusí příště znovu', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $this->phones->device('ios', live: ['live_activity_token' => 'live-1']);
    $this->phones->apns = fn (string $token) => 503;
    expect(NextStops::sync())->toHaveCount(1);

    $this->phones->apns = fn (string $token) => 200;
    expect(NextStops::sync())->toHaveCount(1)
        ->and(NextStops::sync())->toBe([]);
});

it('Android: datová zpráva pro trvalou notifikaci jednou a po posledním termínu zpráva, která ji ruší', function () {
    NotificationsGrant::give($this->scene->company->id, $this->scene->workerId);
    $id = $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $this->phones->device('android', 'fcm-1');

    $sent = NextStops::sync();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]['message']['token'])->toBe('fcm-1')
        ->and($sent[0]['message']['data']['type'])->toBe('next_stop')
        ->and($sent[0]['message']['data']['appointment_id'])->toBe($id)
        ->and($sent[0]['message'])->not->toHaveKey('notification')
        ->and(NextStops::sync())->toBe([]);

    $this->travelTo(Appointments::at('2027-03-01 10:00'));
    $sent = NextStops::sync();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]['message']['data'])->toBe(['type' => 'next_stop'])
        ->and(NextStops::sync())->toBe([]);
});

it('Android: po přeinstalaci (nový push token) dostane zastávku znovu, stejný token nic nepošle', function () {
    NotificationsGrant::give($this->scene->company->id, $this->scene->workerId);
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $device = $this->phones->device('android', 'fcm-1');
    expect(NextStops::sync())->toHaveCount(1);

    $this->phones->device('android', 'fcm-1', id: $device);
    expect(NextStops::sync())->toBe([]);

    $this->phones->device('android', 'fcm-2', id: $device);
    $sent = NextStops::sync();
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
    expect([NextStops::stored($device)->live_activity_token, NextStops::stored($device)->live_activity_start_token])->toBe(['live-1', 'start-1'])
        ->and(NextStops::stored($device)->live_activity_started_at)->not->toBeNull();

    $put(['live_activity_token' => null])->assertOk();
    expect(NextStops::stored($device)->live_activity_token)->toBeNull()
        ->and(NextStops::stored($device)->live_activity_started_at)->toBeNull()
        ->and(NextStops::stored($device)->live_activity_closed_at)->not->toBeNull()
        ->and(NextStops::stored($device)->live_activity_start_token)->toBe('start-1');

    $put(['live_activity_token' => 'live-2', 'signing_public_key' => 'x'])->assertStatus(422);
});

it('Android: nový push token po konci posledního termínu pošle zrušení, ať na obrazovce nezůstane zákazník', function () {
    NotificationsGrant::give($this->scene->company->id, $this->scene->workerId);
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $device = $this->phones->device('android', 'fcm-1');
    expect(NextStops::sync())->toHaveCount(1);

    $this->travelTo(Appointments::at('2027-03-01 10:00'));
    $this->phones->fcm = fn (string $token) => $token === 'fcm-1' ? 404 : 200;
    expect(NextStops::sync())->toHaveCount(1)
        ->and(NextStops::stored($device)->push_token)->toBeNull();

    $this->phones->device('android', 'fcm-2', id: $device);
    $sent = NextStops::sync();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['message']['token'])->toBe('fcm-2')
        ->and($sent[0]['message']['data'])->toBe(['type' => 'next_stop'])
        ->and(NextStops::sync())->toBe([]);
});

it('Android: odmítnutý push token se smaže a ostatní telefony zastávku dostanou', function () {
    NotificationsGrant::give($this->scene->company->id, $this->scene->workerId);
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $gone = $this->phones->device('android', 'fcm-gone');
    $other = $this->phones->device('android', 'fcm-ok');
    $this->phones->fcm = fn (string $token) => $token === 'fcm-gone' ? 404 : 200;

    expect(NextStops::sync())->toHaveCount(2)
        ->and(NextStops::stored($gone)->push_token)->toBeNull()
        ->and(NextStops::stored($other)->push_token)->toBe('fcm-ok')
        ->and(NextStops::stored($other)->next_stop_sent)->not->toBeNull()
        ->and(NextStops::sync())->toBe([]);
});

it('Android: bez uděleného přístupu k oznámením zastávka neodejde, živá aktivita iPhonu ho nepotřebuje', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $this->phones->device('android', 'fcm-1');
    expect(NextStops::sync())->toBe([]);

    $this->phones->device('ios', live: ['live_activity_start_token' => 'start-1']);
    expect(NextStops::syncLive())->toBe([['start-1', 'start']]);
});

it('Android: po odebrání přístupu telefon dostane jednou zrušení bez údajů, po novém udělení zastávku znovu', function () {
    $id = $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    NotificationsGrant::give($this->scene->company->id, $this->scene->workerId);
    $this->phones->device('android', 'fcm-1');
    expect(NextStops::sync())->toHaveCount(1);

    app(Actions::class)->run(Actor::tradesman($this->scene->company->id, $this->scene->workerId), new RevokeAccess('notifications'));
    $sent = NextStops::sync();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['message']['data'])->toBe(['type' => 'next_stop'])
        ->and(NextStops::sync())->toBe([]);

    NotificationsGrant::give($this->scene->company->id, $this->scene->workerId);
    expect(NextStops::sync()[0]['message']['data']['appointment_id'])->toBe($id);
});

it('člen dvou firem s přístupem jen v jedné dostane na Android její zastávku, i když je vzdálenější; iPhone nejbližší', function () {
    $later = $this->scene->agreed(Appointments::slot('2027-03-01 11:00'));
    NotificationsGrant::give($this->scene->company->id, $this->scene->workerId);
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, (new User)->forceFill(['id' => $this->scene->workerId]));
    $nearest = Appointments::scene($other, '603111222', $this->scene->workerId)->agreed(Appointments::slot('2027-03-01 09:00'));

    $this->phones->device('android', 'fcm-1');
    $sent = NextStops::sync();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['message']['data']['appointment_id'])->toBe($later);

    $this->phones->device('ios', live: ['live_activity_start_token' => 'start-1']);
    expect(NextStops::live(NextStops::sync()[0])[2]['appointment_id'])->toBe($nearest);
});
