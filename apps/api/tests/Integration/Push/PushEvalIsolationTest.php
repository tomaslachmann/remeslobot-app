<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Evals\Running\Isolation\Isolation;
use App\Domain\Events\EventConsumers;
use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Users\Actions\RegisterDevice;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Push\FakePushGateway;
use Tests\Support\Push\NotificationsGrant;

/*
 * Eval sada push neodešle (#245): odeslání jde jobem a prázdná fronta eval izolace ho zahodí, i když eval
 * pouští konzumenty událostí ve svém procesu. Mimo izolaci tentýž návrh push pošle.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->ios = new FakePushGateway('ios');
    app()->instance(PushGateways::class, new PushGateways([$this->ios, new FakePushGateway('android')]));
    $this->company = Companies::create('Elektro Novák');
    $user = Proposals::tradesman($this->company);
    $device = (string) Str::uuid7();
    app(Actions::class)->run(Actor::user($user), new RegisterDevice($device, 'ios', 'token-1'), 'device-'.$device);
    NotificationsGrant::give($this->company->id, $user);
    app(EventConsumers::class)->run();
    $this->room = Proposals::room($this->company);
    app(EventConsumers::class)->run();
});

it('v eval izolaci žádný push neodejde', function () {
    app(Isolation::class)->during(function () {
        Proposals::raise($this->company, 'notice', ['text' => 'Ahoj.'], $this->room);
        app(EventConsumers::class)->run();
    });

    expect($this->ios->sent)->toBe([]);
});

it('mimo izolaci tentýž návrh push pošle', function () {
    Proposals::raise($this->company, 'notice', ['text' => 'Ahoj.'], $this->room);
    app(EventConsumers::class)->run();

    expect($this->ios->sent)->toHaveCount(1);
});
