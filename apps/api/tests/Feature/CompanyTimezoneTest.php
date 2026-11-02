<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Akce\PrectiPasmoAPrejmenuj;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Firmy;

/**
 * Firma s pásmem uloženým přímo do sloupce, mimo ověření zápisu.
 */
function firmaSUlozenymPasmem(string $pasmo): string
{
    $id = (string) Str::uuid7();
    app(Actions::class)->run(Actor::system($id), new VlozRadek('companies', [
        'id' => $id,
        'slug' => 'hajek-'.Str::lower(Str::random(6)),
        'name' => 'Hájek podlahy',
        'timezone' => $pasmo,
    ]));

    return $id;
}

it('firma čte časové pásmo jako Timezone', function () {
    $firma = Firmy::vytvor('Hájek podlahy');

    expect($firma->timezone)->toBeInstanceOf(Timezone::class)
        ->and($firma->timezone->name)->toBe('Europe/Prague');
});

it('firma založená přes CreateCompany má pásmo hned, ne až po načtení', function () {
    $zalozena = null;
    Company::created(function (Company $firma) use (&$zalozena) {
        $zalozena = $firma;
    });

    Firmy::vytvor('Hájek podlahy');

    expect($zalozena)->toBeInstanceOf(Company::class)
        ->and($zalozena?->timezone->name)->toBe('Europe/Prague');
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

it('chybějící pásmo je srozumitelná chyba', function () {
    new Company(['timezone' => null]);
})->throws(InvalidArgumentException::class, 'Časové pásmo chybí.');

// Přečtená hodnota je platné pásmo, jen se zastaralým názvem: jinde se uloží kanonicky,
// stejně jako kdyby přišla jako text. Odmítnout ji by nic nechránilo.
it('přečtené pásmo zapsané do jiné nebo nové firmy se uloží kanonicky', function () {
    $prectene = Timezone::fromStored('Europe/Kiev');
    $nova = new Company(['timezone' => $prectene]);
    $jina = Firmy::vytvor('Novák instalace');
    $jina->timezone = $prectene;

    expect($nova->getAttributes()['timezone'])->toBe('Europe/Kyiv')
        ->and($jina->getDirty())->toBe(['timezone' => 'Europe/Kyiv']);
});

it('uložené pásmo se přečte beze změny a model se tím nezmění', function (string $pasmo) {
    $id = firmaSUlozenymPasmem($pasmo);
    $firma = CompanyContext::run($id, fn () => Company::query()->findOrFail($id));

    expect($firma->timezone->name)->toBe($pasmo)
        ->and($firma->getDirty())->toBe([]);
})->with([
    'zpětně kompatibilní název' => 'Europe/Kiev',
    'název, který databáze pásem v PHP už nezná' => 'Canada/East-Saskatchewan',
]);

it('uložená zkratka místo pásma je při čtení chyba, ne tichý výpočet bez letního času', function () {
    $id = firmaSUlozenymPasmem('CET');

    CompanyContext::run($id, fn () => Company::query()->findOrFail($id)->timezone);
})->throws(UnexpectedValueException::class, 'CET');

it('jiná změna firmy po přečtení pásma ho při uložení nepřepíše', function () {
    $id = firmaSUlozenymPasmem('Europe/Kiev');

    $vysledek = app(Actions::class)->run(Actor::system($id), new PrectiPasmoAPrejmenuj('Hájek a syn'));
    $radek = CompanyContext::run($id, fn () => DB::table('companies')->where('id', $id)->first(['name', 'timezone']));

    expect($vysledek->data)->toBe(['timezone' => 'Europe/Kiev'])
        ->and($radek?->name)->toBe('Hájek a syn')
        ->and($radek?->timezone)->toBe('Europe/Kiev');
});
