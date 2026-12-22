<?php

use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Push\NextStop\EndNextStop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Push\NextStops;

/*
 * Život živé aktivity s další zastávkou na iPhonu (#495): obnova před 8hodinovým limitem iOS, zavření uživatelem,
 * přeinstalace, nezdařené ukončení a úklid po odhlášení telefonu. Poskytovatelé APNs a FCM jsou fake.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    // Pondělí.
    $this->travelTo(Appointments::at('2027-03-01 07:00'));
    $this->scene = Appointments::scene();
    $this->phones = new NextStops($this->scene->workerId);
});

it('před 8hodinovým limitem iOS starou aktivitu ukončí a spustí novou', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 15:00'));
    $device = $this->phones->device('ios', live: ['live_activity_start_token' => 'start-1']);
    expect(NextStops::sync())->toHaveCount(1);
    $this->phones->device('ios', live: ['live_activity_token' => 'live-1'], id: $device);

    $this->travelTo(Appointments::at('2027-03-01 14:44'));
    expect(NextStops::sync())->toBe([]);

    $this->travelTo(Appointments::at('2027-03-01 14:45'));
    expect(NextStops::syncLive())->toBe([['live-1', 'end'], ['start-1', 'start']])
        ->and(NextStops::stored($device)->live_activity_token)->toBeNull()
        ->and(CarbonImmutable::parse(NextStops::stored($device)->live_activity_started_at)->equalTo(Appointments::at('2027-03-01 14:45')))->toBeTrue()
        ->and(NextStops::sync())->toBe([]);
});

it('aktivitu, kterou server nemá čím obnovit, před limitem aspoň ukončí', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 15:00'));
    $this->phones->device('ios', live: ['live_activity_token' => 'live-1']);
    expect(NextStops::sync())->toHaveCount(1);

    $this->travelTo(Appointments::at('2027-03-01 14:45'));
    $sent = NextStops::sync();

    expect($sent)->toHaveCount(1)
        ->and(array_slice(NextStops::live($sent[0]), 0, 2))->toBe(['live-1', 'end'])
        ->and(NextStops::sync())->toBe([]);
});

it('nezdařené spuštění opakuje s odstupem, aby na telefonu nevzniklo víc aktivit', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $this->phones->device('ios', live: ['live_activity_start_token' => 'start-1']);
    $this->phones->apns = fn (string $token) => 503;
    expect(NextStops::sync())->toHaveCount(1);

    $this->phones->apns = fn (string $token) => 200;
    $this->travelTo(Appointments::at('2027-03-01 07:04'));
    expect(NextStops::sync())->toBe([]);
    $this->travelTo(Appointments::at('2027-03-01 07:06'));
    expect(NextStops::sync())->toHaveCount(1)
        ->and(NextStops::sync())->toBe([]);
});

it('token zaregistrovaný během odesílání se nepřepíše a zastávku dostane příště', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $device = $this->phones->device('ios', live: ['live_activity_token' => 'live-1']);
    $this->phones->apns = function (string $token) use ($device): int {
        if ($token === 'live-1') {
            $this->phones->device('ios', live: ['live_activity_token' => 'live-2'], id: $device);
        }

        return 200;
    };

    expect(NextStops::live(NextStops::sync()[0])[0])->toBe('live-1')
        ->and(NextStops::stored($device)->live_activity_token)->toBe('live-2');
    $sent = NextStops::sync();

    expect($sent)->toHaveCount(1)
        ->and(array_slice(NextStops::live($sent[0]), 0, 2))->toBe(['live-2', 'update'])
        ->and(NextStops::sync())->toBe([]);
});

it('zavřená aktivita se ten den nevrátí, ani s novým termínem, a druhý den ano (22. 12. 2026)', function (bool $reported) {
    $this->scene->agreed(Appointments::slot('2027-03-01 15:00'));
    $this->scene->otherCustomer()->agreed(Appointments::slot('2027-03-02 09:00'));
    $device = $this->phones->device('ios', live: ['live_activity_token' => 'live-1', 'live_activity_start_token' => 'start-1']);
    // Zavření ohlásí aplikace, nebo ho server pozná z odmítnutého tokenu.
    $this->phones->apns = fn (string $token) => $reported ? 200 : 410;
    expect(NextStops::syncLive())->toBe([['live-1', 'update']]);
    if ($reported) {
        $this->phones->device('ios', live: ['live_activity_token' => null], id: $device);
    }
    $this->phones->apns = fn (string $token) => 200;

    expect(NextStops::sync())->toBe([]);
    $this->travelTo(Appointments::at('2027-03-01 14:45'));
    expect(NextStops::sync())->toBe([]);
    $this->travelTo(Appointments::at('2027-03-01 16:00'));
    $this->scene->otherCustomer('604111222')->agreed(Appointments::slot('2027-03-01 18:00'));
    expect(NextStops::sync())->toBe([]);

    $this->travelTo(Appointments::at('2027-03-02 05:59'));
    expect(NextStops::sync())->toBe([]);
    $this->travelTo(Appointments::at('2027-03-02 06:00'));
    expect(NextStops::syncLive())->toBe([['start-1', 'start']]);
})->with(['APNs' => false, 'aplikace' => true]);

it('zavření, na které server přijde až při obnově nebo po posledním termínu, platí stejně', function (string $start, string $noticed) {
    $this->scene->agreed(Appointments::slot('2027-03-01 '.$start));
    $this->phones->device('ios', live: ['live_activity_token' => 'live-1', 'live_activity_start_token' => 'start-1']);
    expect(NextStops::sync())->toHaveCount(1);
    $this->phones->apns = fn (string $token) => $token === 'live-1' ? 410 : 200;

    $this->travelTo(Appointments::at($noticed));
    expect(NextStops::syncLive())->toBe([['live-1', 'end']]);
    $this->scene->otherCustomer()->agreed(Appointments::slot('2027-03-01 18:00'));

    expect(NextStops::sync())->toBe([]);
})->with(['obnova' => ['15:00', '2027-03-01 14:45'], 'po posledním termínu' => ['09:00', '2027-03-01 10:00']]);

it('návštěva přes půlnoc, kterou uživatel večer zavřel, se po půlnoci nevrátí', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 21:30', 240));
    $device = $this->phones->device('ios', live: ['live_activity_token' => 'live-1', 'live_activity_start_token' => 'start-1']);
    expect(NextStops::sync())->toHaveCount(1);
    $this->travelTo(Appointments::at('2027-03-01 21:45'));
    $this->phones->device('ios', live: ['live_activity_token' => null], id: $device);

    $this->travelTo(Appointments::at('2027-03-02 00:30'));
    expect(NextStops::sync())->toBe([]);
});

it('null těsně po spuštění ze serveru druhou aktivitu nespustí a token nové aktivity ji zase zapojí', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $this->scene->otherCustomer()->agreed(Appointments::slot('2027-03-01 11:00'));
    $device = $this->phones->device('ios', live: ['live_activity_start_token' => 'start-1']);
    expect(NextStops::syncLive())->toBe([['start-1', 'start']]);

    $this->phones->device('ios', live: ['live_activity_token' => null], id: $device);
    expect(NextStops::sync())->toBe([]);
    $this->phones->device('ios', live: ['live_activity_token' => 'live-1'], id: $device);
    expect(NextStops::syncLive())->toBe([['live-1', 'update']]);

    $this->travelTo(Appointments::at('2027-03-01 10:00'));
    expect(NextStops::syncLive())->toBe([['live-1', 'update']]);
});

it('po přeinstalaci (nový push token a žádná aktivita) se zastávka spustí hned', function (bool $closed) {
    $this->scene->agreed(Appointments::slot('2027-03-01 15:00'));
    $device = $this->phones->device('ios', 'apns-1', ['live_activity_token' => 'live-1', 'live_activity_start_token' => 'start-1']);
    expect(NextStops::sync())->toHaveCount(1);
    if ($closed) {
        $this->phones->device('ios', 'apns-1', ['live_activity_token' => null], $device);
    }

    $this->phones->device('ios', 'apns-2', ['live_activity_token' => null, 'live_activity_start_token' => 'start-2'], $device);

    expect(NextStops::syncLive())->toBe([['start-2', 'start']])
        ->and(NextStops::sync())->toBe([]);
})->with(['aktivita běžela' => false, 'aktivitu předtím zavřel' => true]);

it('obnova počká, dokud se stará aktivita neukončí, nejdéle do 8 hodin od začátku', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 15:00'));
    $device = $this->phones->device('ios', live: ['live_activity_token' => 'live-1', 'live_activity_start_token' => 'start-1']);
    expect(NextStops::sync())->toHaveCount(1);
    $this->phones->apns = fn (string $token) => $token === 'live-1' ? 503 : 200;

    foreach (['2027-03-01 14:45', '2027-03-01 14:59'] as $waiting) {
        $this->travelTo(Appointments::at($waiting));
        expect(NextStops::syncLive())->toBe([['live-1', 'end']])
            ->and(NextStops::stored($device)->live_activity_token)->toBe('live-1');
    }
    $this->travelTo(Appointments::at('2027-03-01 15:00'));
    expect(NextStops::syncLive())->toBe([['live-1', 'end'], ['start-1', 'start']])
        ->and(NextStops::sync())->toBe([]);
});

it('po 8 hodinách odmítnutý token neznamená zavření: aktivitu ukončil iOS a nová se spustí', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 15:00'));
    $this->phones->device('ios', live: ['live_activity_token' => 'live-1', 'live_activity_start_token' => 'start-1']);
    expect(NextStops::sync())->toHaveCount(1);
    $this->phones->apns = fn (string $token) => $token === 'live-1' ? 410 : 200;

    $this->travelTo(Appointments::at('2027-03-01 15:00'));
    expect(NextStops::syncLive())->toBe([['live-1', 'end'], ['start-1', 'start']]);
});

it('když obnova starou ukončí a novou nespustí, další pokus to nebere jako zavření uživatelem', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 15:00'));
    $device = $this->phones->device('ios', live: ['live_activity_token' => 'live-1', 'live_activity_start_token' => 'start-1']);
    expect(NextStops::sync())->toHaveCount(1);
    $this->phones->apns = fn (string $token) => $token === 'start-1' ? 503 : 200;
    $this->travelTo(Appointments::at('2027-03-01 14:45'));
    expect(NextStops::syncLive())->toBe([['live-1', 'end'], ['start-1', 'start']]);
    // Aplikace ohlásí, že stará aktivita skončila.
    $this->phones->device('ios', live: ['live_activity_token' => null], id: $device);

    $this->phones->apns = fn (string $token) => 200;
    $this->travelTo(Appointments::at('2027-03-01 14:51'));
    expect(NextStops::syncLive())->toBe([['start-1', 'start']]);
});

it('nezdařené ukončení po posledním termínu se zkouší, dokud neprojde', function () {
    $this->scene->agreed(Appointments::slot('2027-03-01 09:00'));
    $device = $this->phones->device('ios', live: ['live_activity_token' => 'live-1']);
    expect(NextStops::sync())->toHaveCount(1);
    $this->travelTo(Appointments::at('2027-03-01 10:00'));
    $this->phones->apns = fn (string $token) => 503;

    expect(NextStops::syncLive())->toBe([['live-1', 'end']])
        ->and(NextStops::stored($device)->live_activity_token)->toBe('live-1')
        ->and(NextStops::stored($device)->live_activity_started_at)->not->toBeNull();

    $this->phones->apns = fn (string $token) => 200;
    expect(NextStops::syncLive())->toBe([['live-1', 'end']])
        ->and(NextStops::sync())->toBe([]);
});

/** @param array<string, string|null> $device */
function endNextStop(int $attempt, array $device = []): EndNextStop
{
    $job = (new EndNextStop('ios', [
        'push_token' => null, 'live_activity_token' => 'live-1', 'live_activity_start_token' => null,
        'live_activity_started_at' => CarbonImmutable::now()->toIso8601String(), 'live_activity_closed_at' => null, 'next_stop_sent' => 'x', ...$device,
    ]))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    $job->handle(app(PushGateways::class));

    return $job;
}

it('úklid odhlášeného telefonu se při výpadku opakuje s rostoucím odstupem a nakonec se ohlásí v logu', function () {
    $this->phones->apns = fn (string $token) => 503;
    foreach ([1 => 60, 2 => 300, 3 => 900, 4 => 3600] as $attempt => $delay) {
        endNextStop($attempt)->assertReleased($delay);
    }

    Log::spy();
    endNextStop(5)->assertNotReleased();
    Log::shouldHaveReceived('warning')->once()->with('Další zastávku se z odhlášeného telefonu nepodařilo uklidit.', ['platform' => 'ios']);
});

it('úklid se neopakuje, když prošel, chybí klíče nebo není kam poslat', function (array $device, bool $keys) {
    if (! $keys) {
        config(['push.apns.authorization' => null]);
    }
    Log::spy();

    endNextStop(5, $device)->assertNotReleased();
    endNextStop(1, $device)->assertNotReleased();
    Log::shouldNotHaveReceived('warning');
})->with(['prošel' => [[], true], 'bez klíčů' => [[], false], 'bez tokenu' => [['live_activity_token' => null], true]]);
