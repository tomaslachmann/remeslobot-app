<?php

use App\Domain\Sms\Drivers\SmsDrivers;
use App\Domain\Users\Codes\Channels\CodeChannels;
use App\Domain\Users\Consents\Consents;
use App\Domain\Users\Methods\SignInMethod;
use App\Domain\Users\Methods\SignInMethods;
use Tests\Support\Arch\RegistryModules;

it('registry obsahují všechny moduly ze svých podsložek', function () {
    // Ve složce Apple bydlí i kroky po výmazu účtu (mají vlastní registr a `name()`): způsoby přihlášení jsou jen {@see SignInMethod}.
    expect(app(SignInMethods::class)->names())->toEqualCanonicalizing(RegistryModules::names('app/Domain/Users', ['Methods'], SignInMethod::class))
        ->and(app(Consents::class)->names())->toEqualCanonicalizing(RegistryModules::names('app/Domain/Users', ['Consents']))
        ->and(app(CodeChannels::class)->names())->toEqualCanonicalizing(RegistryModules::names('app/Domain/Users', ['Codes/Channels']))
        ->and(app(SmsDrivers::class)->names())->toEqualCanonicalizing(RegistryModules::names('app/Domain/Sms', ['Drivers']));
});

it('registrace vyžaduje všechny registrované souhlasy a uloží jejich verze', function () {
    expect(app(Consents::class)->missingFrom(['terms']))->toBe(['ai_assistant'])
        ->and(app(Consents::class)->missingFrom(['terms', 'ai_assistant']))->toBe([])
        ->and(app(Consents::class)->unknownIn(['terms', 'newsletter']))->toBe(['newsletter'])
        ->and(app(Consents::class)->unknownIn(['terms', 'ai_assistant']))->toBe([]);
});
