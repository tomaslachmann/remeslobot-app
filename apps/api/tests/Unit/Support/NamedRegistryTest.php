<?php

use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\Phone\PhoneRegion;
use App\Domain\People\Identifiers\Phone\PhoneType;
use App\Domain\Rooms\Channels\Channels;
use Illuminate\Foundation\Application;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\People\FixedPhoneRegion;

it('bind zaregistruje registr jako singleton z modulů pod tagem', function () {
    $app = new Application(PhpFiles::root());
    $app->instance(PhoneRegion::class, new FixedPhoneRegion('CZ'));
    $app->tag([PhoneType::class], 'identifier_types');

    IdentifierTypes::bind($app, 'identifier_types');

    expect($app->make(IdentifierTypes::class)->names())->toBe(['phone'])
        ->and($app->make(IdentifierTypes::class))->toBe($app->make(IdentifierTypes::class));
});

it('bind odmítne registr s vlastním konstruktorem hned při registraci', function () {
    $app = new Application(PhpFiles::root());

    expect(fn () => Channels::bind($app, 'channels'))->toThrow(LogicException::class, Channels::class.' má vlastní konstruktor, registruj ho vlastní továrnou.')
        ->and($app->bound(Channels::class))->toBeFalse();
});
