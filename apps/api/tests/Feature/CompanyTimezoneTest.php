<?php

use App\Domain\Company\Company;
use App\Support\Time\Timezone;
use Tests\Support\Firmy;

it('firma čte časové pásmo jako Timezone', function () {
    $firma = Firmy::vytvor('Hájek podlahy');

    expect($firma->timezone)->toBeInstanceOf(Timezone::class)
        ->and($firma->timezone->name)->toBe('Europe/Prague');
});

it('zápis pásma firmy ho ověří a uloží kanonický název', function (Timezone|string $pasmo) {
    $firma = new Company(['timezone' => $pasmo]);

    expect($firma->getAttributes()['timezone'])->toBe('Europe/Kyiv')
        ->and($firma->timezone->name)->toBe('Europe/Kyiv')
        ->and($firma->toArray()['timezone'])->toBe('Europe/Kyiv');
})->with([
    'zpětně kompatibilní název' => 'Europe/Kiev',
    'hodnota Timezone' => fn () => Timezone::fromName('Europe/Kiev'),
]);

it('pásmo firmy nejde zapsat jako zkratku', function () {
    new Company(['timezone' => 'CET']);
})->throws(InvalidArgumentException::class);
