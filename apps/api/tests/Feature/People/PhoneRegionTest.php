<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Actions\SetPhoneRegion;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\Rooms\Channels\Sms\SmsChannel;
use App\Domain\Rooms\Senders\SenderIdentification;
use App\Domain\Rooms\Senders\SenderKind;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Firmy;
use Tests\Support\People;

it('normalizuje podle nastavení každé firmy a mezinárodní čísla zachovává', function () {
    [$cz, $sk] = Firmy::dve();
    expect(app(Actions::class)->run(Actor::system($sk->id), new SetPhoneRegion('SK', 1))->ok())->toBeTrue();
    $types = app(IdentifierTypes::class);
    $identify = fn ($company, $number) => CompanyContext::run($company->id, fn () => $types->identify('phone', $number)->value);

    expect($identify($cz, '905 123 456'))->toBe('+420905123456')
        ->and($identify($sk, '0905 123 456'))->toBe('+421905123456')
        ->and($identify($cz, '+421 905 123 456'))->toBe('+421905123456')
        ->and($identify($sk, '+420 777 123 456'))->toBe('+420777123456')
        ->and($identify($cz, '777 123 456'))->toBe('+420777123456');
});

it('příchozí zprávu spáruje podle regionu její firmy', function () {
    [$cz, $sk] = Firmy::dve();
    app(Actions::class)->run(Actor::system($sk->id), new SetPhoneRegion('SK', 1));
    $person = People::create($sk, 'Jana', '+421905123456');
    $sender = app(SenderIdentification::class)->identify($sk->id, new SmsChannel, '0905 123 456');

    expect($sender->kind)->toBe(SenderKind::Known)->and($sender->personId)->toBe($person)
        ->and(app(SenderIdentification::class)->identify($cz->id, new SmsChannel, '0905 123 456')->personId)->toBeNull();
});

it('neplatný region odmítne a zastaralou verzi nezapíše', function () {
    [$company] = Firmy::dve();
    $actions = app(Actions::class);
    $actor = Actor::system($company->id);
    expect($actions->run($actor, new SetPhoneRegion('XX', 1))->data['code'])->toBe('invalid_phone_region')
        ->and($actions->run($actor, new SetPhoneRegion('SK', 1))->ok())->toBeTrue()
        ->and($actions->run($actor, new SetPhoneRegion('CZ', 1))->outcome)->toBe(Outcome::Conflict)
        ->and(CompanyContext::run($company->id, fn () => app(IdentifierTypes::class)->identify('phone', '0905123456')->value))->toBe('+421905123456');
});
