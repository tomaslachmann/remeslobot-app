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
    /** @var Request $request */
    [$request] = Http::recorded()[0];
    $aps = $request['aps'];

    expect($request->url())->toBe('https://apns.test/3/device/tok%20en')
        ->and($request->header('apns-topic'))->toBe(['cz.remeslobot.app'])
        ->and($request->header('apns-collapse-id'))->toBe(['customer:abc'])
        ->and($request->header('apns-push-type'))->toBe(['alert'])
        ->and($request->header('apns-priority'))->toBe(['10'])
        ->and($request->header('authorization'))->toBe(['bearer jwt'])
        ->and($aps['alert'])->toBe(['title' => 'Nováková', 'body' => 'Jana Nováková má potvrzený termín ve středu v 9:00.'])
        ->and($aps['category'])->toBe('notice')
        ->and($aps['thread-id'])->toBe('customer:abc')
        ->and((array) $request['data'])->toBe(['proposal_id' => 'p1']);
});

it('APNs: zrušený token je neplatný, jiná chyba token nechá', function (int $status, ?string $reason, PushResult $expected) {
    configureApns();
    Http::fake(['apns.test/*' => Http::response($reason === null ? [] : ['reason' => $reason], $status)]);

    expect((new ApnsGateway)->send(pushMessage(), 'token'))->toBe($expected);
})->with([
    'odhlášené zařízení' => [410, 'Unregistered', PushResult::InvalidToken],
    'špatný token může být záměna prostředí' => [400, 'BadDeviceToken', PushResult::Failed],
    'token jiné aplikace může být špatný topic' => [400, 'DeviceTokenNotForTopic', PushResult::Failed],
    'vypršel podpis poskytovatele' => [403, 'ExpiredProviderToken', PushResult::Failed],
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

function fcmError(int $status, string $errorStatus, array $details = []): array
{
    return ['status' => $status, 'body' => ['error' => ['status' => $errorStatus, 'details' => $details]]];
}

it('FCM: neplatný token je jen výslovné UNREGISTERED nebo chyba pole tokenu, jinak token zůstává', function (array $error, PushResult $expected) {
    configureFcm();
    Http::fake(['fcm.test/*' => Http::response($error['body'], $error['status'])]);

    expect((new FcmGateway)->send(pushMessage(), 'token'))->toBe($expected);
})->with([
    'odhlášený token' => [fcmError(404, 'NOT_FOUND', [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']]), PushResult::InvalidToken],
    'poškozený token' => [fcmError(400, 'INVALID_ARGUMENT', [['@type' => 'type.googleapis.com/google.rpc.BadRequest', 'fieldViolations' => [['field' => 'message.token', 'description' => 'invalid']]]]), PushResult::InvalidToken],
    'špatný projekt (404 bez UNREGISTERED)' => [fcmError(404, 'NOT_FOUND'), PushResult::Failed],
    'jiné pole 400' => [fcmError(400, 'INVALID_ARGUMENT', [['fieldViolations' => [['field' => 'message.data', 'description' => 'x']]]]), PushResult::Failed],
    'výpadek' => [fcmError(503, 'UNAVAILABLE'), PushResult::Failed],
]);

it('prázdný collapse klíč a kategorie se neposílají jako prázdné hlavičky a pole', function () {
    configureApns();
    configureFcm();
    Http::fake(['*' => Http::response('', 200)]);
    $message = new PushMessage('T', 'B', '', '');

    (new ApnsGateway)->send($message, 'a');
    (new FcmGateway)->send($message, 'f');

    Http::assertSent(fn (Request $request) => ! str_contains($request->url(), 'apns') || (! $request->hasHeader('apns-collapse-id') && ! isset($request['aps']['thread-id']) && ! isset($request['aps']['category'])));
    Http::assertSent(fn (Request $request) => ! str_contains($request->url(), 'fcm') || (! isset($request['message']['android']) && ! isset($request['message']['data']['category'])));
});

it('neplatné UTF-8 v akcích neshodí odeslání', function () {
    configureFcm();
    Http::fake(['fcm.test/*' => Http::response([], 200)]);

    $broken = new PushMessage('T', 'B', 'k', 'c', [['id' => 'a', 'title' => "\xB1\x31"]]);

    expect((new FcmGateway)->send($broken, 'f'))->toBe(PushResult::Sent);
});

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
