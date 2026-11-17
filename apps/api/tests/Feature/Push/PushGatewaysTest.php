<?php

use App\Domain\Push\Gateways\Apns\ApnsGateway;
use App\Domain\Push\Gateways\Fcm\FcmGateway;
use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Push\PushMessage;
use App\Domain\Push\PushResult;
use App\Domain\Users\Platform;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\Arch\RegistryModules;

/*
 * Brány push (#1142): překlad kanonické zprávy do tvaru APNs a FCM bez skutečného volání (`Http::fake`),
 * výsledek podle odpovědi poskytovatele a chování bez konfigurace.
 */

function pushMessage(): PushMessage
{
    return new PushMessage('Nováková', 'Jana Nováková má potvrzený termín ve středu v 9:00.', 'customer:abc', 'notice', [['id' => 'acknowledge', 'title' => 'Beru na vědomí']], ['proposal_id' => 'p1']);
}

function configureApns(): void
{
    config(['push.apns' => ['host' => 'https://apns.test', 'topic' => 'cz.remeslobot.app', 'authorization' => 'bearer jwt']]);
}

function configureFcm(): void
{
    config(['push.fcm' => ['host' => 'https://fcm.test', 'project' => 'remeslobot', 'authorization' => 'Bearer oauth']]);
}

it('registr má bránu pro každou platformu zařízení a modul v podsložce', function () {
    $names = app(PushGateways::class)->names();

    expect($names)->toEqualCanonicalizing(array_map(fn (Platform $platform) => $platform->value, Platform::cases()))
        ->and($names)->toEqualCanonicalizing(RegistryModules::names('app/Domain/Push', ['Gateways']));
});

it('APNs: zprávu přeloží do tvaru APNs a přijetí je odeslání', function () {
    configureApns();
    Http::fake(['apns.test/*' => Http::response('', 200)]);

    $result = app(PushGateways::class)->get('ios')->send(pushMessage(), 'tok en');

    expect($result)->toBe(PushResult::Sent);
    Http::assertSent(function (Request $request) {
        $aps = $request['aps'];

        return $request->url() === 'https://apns.test/3/device/tok%20en'
            && $request->header('apns-topic') === ['cz.remeslobot.app']
            && $request->header('apns-collapse-id') === ['customer:abc']
            && $request->header('authorization') === ['bearer jwt']
            && $aps['alert'] === ['title' => 'Nováková', 'body' => 'Jana Nováková má potvrzený termín ve středu v 9:00.']
            && $aps['category'] === 'notice' && $aps['thread-id'] === 'customer:abc'
            && $request['data'] === ['proposal_id' => 'p1'];
    });
});

it('APNs: zrušený token je neplatný, jiná chyba token nechá', function (int $status, ?string $reason, PushResult $expected) {
    configureApns();
    Http::fake(['apns.test/*' => Http::response($reason === null ? [] : ['reason' => $reason], $status)]);

    expect((new ApnsGateway)->send(pushMessage(), 'token'))->toBe($expected);
})->with([
    'odhlášené zařízení' => [410, 'Unregistered', PushResult::InvalidToken],
    'špatný token' => [400, 'BadDeviceToken', PushResult::InvalidToken],
    'výpadek' => [503, 'ServiceUnavailable', PushResult::Failed],
    'jiná chyba požadavku' => [400, 'PayloadTooLarge', PushResult::Failed],
]);

it('FCM: zprávu přeloží do tvaru FCM v1', function () {
    configureFcm();
    Http::fake(['fcm.test/*' => Http::response(['name' => 'm'], 200)]);

    $result = app(PushGateways::class)->get('android')->send(pushMessage(), 'tok');

    expect($result)->toBe(PushResult::Sent);
    Http::assertSent(function (Request $request) {
        $message = $request['message'];

        return $request->url() === 'https://fcm.test/v1/projects/remeslobot/messages:send'
            && $request->header('authorization') === ['Bearer oauth']
            && $message['token'] === 'tok'
            && $message['notification']['title'] === 'Nováková'
            && $message['android'] === ['collapse_key' => 'customer:abc', 'notification' => ['tag' => 'customer:abc']]
            && $message['data']['category'] === 'notice' && $message['data']['proposal_id'] === 'p1'
            && json_decode($message['data']['actions'], true) === [['id' => 'acknowledge', 'title' => 'Beru na vědomí']];
    });
});

it('FCM: neexistující token je neplatný, výpadek ne', function (int $status, PushResult $expected) {
    configureFcm();
    Http::fake(['fcm.test/*' => Http::response(['error' => ['status' => $status === 404 ? 'NOT_FOUND' : 'UNAVAILABLE']], $status)]);

    expect((new FcmGateway)->send(pushMessage(), 'token'))->toBe($expected);
})->with([
    'neexistující' => [404, PushResult::InvalidToken],
    'výpadek' => [503, PushResult::Failed],
]);

it('bez konfigurace se nic nevolá a výsledek je unconfigured', function () {
    config(['push.apns' => ['host' => 'https://apns.test', 'topic' => null, 'authorization' => null], 'push.fcm' => ['host' => 'https://fcm.test', 'project' => null, 'authorization' => null]]);
    Http::fake();

    expect((new ApnsGateway)->send(pushMessage(), 't'))->toBe(PushResult::Unconfigured)
        ->and((new FcmGateway)->send(pushMessage(), 't'))->toBe(PushResult::Unconfigured);
    Http::assertNothingSent();
});

it('výpadek spojení je selhání, ne výjimka', function () {
    configureApns();
    Http::fake(fn () => throw new ConnectionException('timeout'));

    expect((new ApnsGateway)->send(pushMessage(), 'token'))->toBe(PushResult::Failed);
});
