<?php

namespace Tests\Support\Push;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Users\Actions\RegisterDevice;
use App\Support\Tenancy\Connections;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Další zastávka v testech (#495): falešní poskytovatelé APNs a FCM, telefony člena a jeden běh plánovače. */
final class NextStops
{
    /** @var Closure(string): int co APNs odpoví na token a co se během odesílání stane */
    public Closure $apns;

    /** @var Closure(string): int totéž pro FCM */
    public Closure $fcm;

    public function __construct(private readonly string $userId)
    {
        config([
            'push.apns' => ['host' => 'https://apns.test', 'topic' => 'cz.remeslobot.app', 'authorization' => 'bearer jwt'],
            'push.fcm' => ['host' => 'https://fcm.test', 'project' => 'remeslobot', 'authorization' => 'Bearer oauth'],
        ]);
        $this->apns = $this->fcm = fn (string $token): int => 200;
        Http::fake([
            'apns.test/*' => fn (Request $request) => Http::response('', ($this->apns)(basename($request->url()))),
            'fcm.test/*' => function (Request $request) {
                $status = ($this->fcm)($request['message']['token']);

                return Http::response($status === 404 ? ['error' => ['details' => [['errorCode' => 'UNREGISTERED']]]] : ['name' => 'm'], $status);
            },
        ]);
    }

    /** @param array<string, string|null> $live */
    public function device(string $platform, ?string $pushToken = null, array $live = [], ?string $id = null, ?string $userId = null): string
    {
        $id ??= (string) Str::uuid7();
        app(Actions::class)->run(Actor::user($userId ?? $this->userId), new RegisterDevice($id, $platform, $pushToken, liveActivity: $live), 'device-'.Str::uuid7());

        return $id;
    }

    public static function stored(string $id): object
    {
        return DB::connection(Connections::OWNER)->table('devices')->where('id', $id)->first();
    }

    /** @return list<Request> co odešlo během `$action` */
    public static function sentDuring(Closure $action): array
    {
        $before = Http::recorded()->count();
        $action();

        return Http::recorded()->slice($before)->map(fn (array $pair): Request => $pair[0])->values()->all();
    }

    /** @return list<Request> co odešlo při jednom spuštění plánovače */
    public static function sync(): array
    {
        return self::sentDuring(fn () => Artisan::call('push:next-stop'));
    }

    /** @return array{string, string, array<string, string>} token, událost a fakta zastávky */
    public static function live(Request $request): array
    {
        /** @var array{aps: array{event: string, content-state: array{name: string, props: string}}} $body */
        $body = $request->data();

        return [basename($request->url()), $body['aps']['event'], json_decode($body['aps']['content-state']['props'], true)];
    }

    /** @return list<array{string, string}> token a událost všeho, co odešlo na živé aktivity při jednom spuštění plánovače */
    public static function syncLive(): array
    {
        return array_map(fn (Request $request) => array_slice(self::live($request), 0, 2), self::sync());
    }
}
