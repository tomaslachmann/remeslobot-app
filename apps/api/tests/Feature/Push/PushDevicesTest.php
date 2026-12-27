<?php

use App\Domain\AccessGrants\Actions\RevokeAccess;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Push\PushDevices;
use App\Domain\Push\PushMessage;
use App\Domain\Push\PushResult;
use App\Domain\Users\Actions\RegisterDevice;
use App\Models\User;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Push\FakePushGateway;
use Tests\Support\Push\NotificationsGrant;

/*
 * Odeslání na zařízení uživatele (#1142): na každé s tokenem branou podle platformy; neplatný token
 * se vymaže existující akcí `RegisterDevice`, cizí zařízení se nedotkne. Bez přístupu k oznámením uděleného v dané
 * firmě neodejde nic (#304).
 */

function addDevice(string $userId, string $platform, ?string $token): string
{
    $id = (string) Str::uuid7();
    app(Actions::class)->run(Actor::user($userId), new RegisterDevice($id, $platform, $token), 'device-'.$id)->ok() || throw new LogicException('Zařízení se nezaregistrovalo.');

    return $id;
}

/** Člen firmy testu, který má povolená oznámení. */
function notifiedMember(object $test): User
{
    $user = Companies::user();
    Companies::addMember($test->company, $user);
    NotificationsGrant::give($test->company->id, $user->id);

    return $user;
}

function storedToken(string $userId, string $deviceId): ?string
{
    $token = UserContext::run($userId, fn () => DB::table('devices')->where('id', $deviceId)->value('push_token'));

    return is_string($token) ? $token : null;
}

beforeEach(function () {
    $this->company = Companies::create('Elektro Novák');
    $this->ios = new FakePushGateway('ios');
    $this->android = new FakePushGateway('android');
    app()->instance(PushGateways::class, new PushGateways([$this->ios, $this->android]));
    $this->message = new PushMessage('Titul', 'Text', 'klic', 'notice');
});

it('pošle zprávu na každé zařízení s tokenem branou jeho platformy', function () {
    $user = notifiedMember($this);
    $phone = addDevice($user->id, 'ios', 'ios-token');
    $tablet = addDevice($user->id, 'android', 'android-token');
    addDevice($user->id, 'ios', null);

    $results = app(PushDevices::class)->send($this->company->id, $user->id, $this->message);

    expect($results)->toBe([$phone => PushResult::Sent, $tablet => PushResult::Sent])
        ->and(array_column($this->ios->sent, 'token'))->toBe(['ios-token'])
        ->and(array_column($this->android->sent, 'token'))->toBe(['android-token'])
        ->and($this->ios->sent[0]['message'])->toBe($this->message);
});

it('neplatný token vymaže, ostatní nechá a cizí zařízení se nedotkne', function () {
    $user = notifiedMember($this);
    $other = Companies::user();
    $dead = addDevice($user->id, 'ios', 'dead');
    $alive = addDevice($user->id, 'android', 'alive');
    $foreign = addDevice($other->id, 'ios', 'dead');
    $this->ios->answer('dead', PushResult::InvalidToken);

    $results = app(PushDevices::class)->send($this->company->id, $user->id, $this->message);

    expect($results[$dead])->toBe(PushResult::InvalidToken)
        ->and(storedToken($user->id, $dead))->toBeNull()
        ->and(storedToken($user->id, $alive))->toBe('alive')
        ->and(storedToken($other->id, $foreign))->toBe('dead');

    // Podruhé už není kam posílat.
    expect(app(PushDevices::class)->send($this->company->id, $user->id, $this->message))->toBe([$alive => PushResult::Sent]);
});

it('selhání poskytovatele token nechá', function () {
    $user = notifiedMember($this);
    $device = addDevice($user->id, 'ios', 'token');
    $this->ios->answer('token', PushResult::Failed);

    expect(app(PushDevices::class)->send($this->company->id, $user->id, $this->message))->toBe([$device => PushResult::Failed])
        ->and(storedToken($user->id, $device))->toBe('token');
});

it('token, který zařízení mezitím dostalo nový, nemaže', function () {
    $user = notifiedMember($this);
    $device = addDevice($user->id, 'ios', 'old');
    $this->ios->answer('old', PushResult::InvalidToken);
    // Aplikace mezitím zaregistrovala nový token.
    $this->ios->beforeSend = fn () => app(Actions::class)->run(Actor::user($user->id), new RegisterDevice($device, 'ios', 'new'), 'refresh-'.$device);

    app(PushDevices::class)->send($this->company->id, $user->id, $this->message);

    expect(storedToken($user->id, $device))->toBe('new');
});

it('chyba jednoho zařízení neshodí ostatní a jeho token zůstává', function () {
    $user = notifiedMember($this);
    $broken = addDevice($user->id, 'ios', 'broken');
    $fine = addDevice($user->id, 'android', 'fine');
    $this->ios->beforeSend = fn () => throw new RuntimeException('poskytovatel spadl');

    $results = app(PushDevices::class)->send($this->company->id, $user->id, $this->message);

    expect($results)->toBe([$broken => PushResult::Failed, $fine => PushResult::Sent])
        ->and(storedToken($user->id, $broken))->toBe('broken');
});

it('znovu zaregistrovaný a znovu odmítnutý token se smaže znovu', function () {
    $user = notifiedMember($this);
    $device = addDevice($user->id, 'ios', 'again');
    $this->ios->answer('again', PushResult::InvalidToken);

    app(PushDevices::class)->send($this->company->id, $user->id, $this->message);
    expect(storedToken($user->id, $device))->toBeNull();

    app(Actions::class)->run(Actor::user($user->id), new RegisterDevice($device, 'ios', 'again'), 'again-'.$device);
    expect(storedToken($user->id, $device))->toBe('again');

    app(PushDevices::class)->send($this->company->id, $user->id, $this->message);
    expect(storedToken($user->id, $device))->toBeNull();
});

it('push dostane jen člen, který má oznámení udělená: ne před udělením, ani po odebrání', function () {
    $user = Companies::user();
    Companies::addMember($this->company, $user);
    // Android 12 a starší oznámení povolí sám, takže token přijde i bez „Povolit“ v aplikaci.
    $device = addDevice($user->id, 'android', 'android-token');
    $send = fn (): array => app(PushDevices::class)->send($this->company->id, $user->id, $this->message);
    expect($send())->toBe([]);

    NotificationsGrant::give($this->company->id, $user->id);
    expect($send())->toBe([$device => PushResult::Sent]);

    app(Actions::class)->run(Actor::tradesman($this->company->id, $user->id), new RevokeAccess('notifications'));
    expect($send())->toBe([])
        ->and($this->android->sent)->toHaveCount(1)
        ->and(storedToken($user->id, $device))->toBe('android-token');
});

it('udělení platí jen pro člena a firmu, kde vzniklo', function () {
    $user = notifiedMember($this);
    $colleague = Companies::user();
    Companies::addMember($this->company, $colleague);
    $second = Companies::create('Druhá firma');
    Companies::addMember($second, $user);
    addDevice($user->id, 'ios', 'granted');
    addDevice($colleague->id, 'ios', 'colleague');

    app(PushDevices::class)->send($second->id, $user->id, $this->message);
    app(PushDevices::class)->send($this->company->id, $colleague->id, $this->message);
    expect($this->ios->sent)->toBe([]);

    app(PushDevices::class)->send($this->company->id, $user->id, $this->message);
    expect(array_column($this->ios->sent, 'token'))->toBe(['granted']);
});
