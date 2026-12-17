<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\Timezone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\ReadTimezoneAndRename;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\Companies;

/**
 * Firma s pásmem uloženým přímo do sloupce, mimo ověření zápisu.
 */
function companyWithStoredTimezone(string $timezone): string
{
    $company = Companies::create('Hájek podlahy');
    app(Actions::class)->run(Actor::system($company->id), new SetRawTimezone($timezone));

    return $company->id;
}

it('firma čte časové pásmo jako Timezone', function () {
    $company = Companies::create('Hájek podlahy');

    expect($company->timezone)->toBeInstanceOf(Timezone::class)
        ->and($company->timezone->name)->toBe('Europe/Prague');
});

it('firma založená přes CreateCompany má pásmo hned, ne až po načtení', function () {
    $created = null;
    Company::created(function (Company $company) use (&$created) {
        $created = $company;
    });

    Companies::create('Hájek podlahy');

    expect($created)->toBeInstanceOf(Company::class)
        ->and($created?->timezone->name)->toBe('Europe/Prague');
});

it('zápis pásma firmy ho ověří a uloží kanonický název', function (Timezone|string $timezone) {
    $company = new Company(['timezone' => $timezone]);

    expect($company->getAttributes()['timezone'])->toBe('Europe/Kyiv')
        ->and($company->timezone->name)->toBe('Europe/Kyiv')
        ->and($company->toArray()['timezone'])->toBe('Europe/Kyiv');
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

// Přečtená hodnota je platné pásmo, jen s názvem, který není kanonický (alias UTC, který
// databáze zná): zápis ji uloží kanonicky, stejně jako kdyby přišla jako text. Odmítnout
// ji by nic nechránilo.
it('přiřazené pásmo Timezone se vždy uloží kanonicky, i zpět do téže firmy', function () {
    $id = companyWithStoredTimezone('Etc/UTC');
    $same = CompanyContext::run($id, fn () => Company::query()->findOrFail($id));
    $read = $same->timezone;
    $same->timezone = $read;
    $new = new Company(['timezone' => $read]);
    $other = Companies::create('Novák instalace');
    $other->timezone = $read;

    expect($same->getDirty())->toBe(['timezone' => 'UTC'])
        ->and($new->getAttributes()['timezone'])->toBe('UTC')
        ->and($other->getDirty())->toBe(['timezone' => 'UTC']);
});

it('přečtené pásmo a změna jiného atributu nechá pásmo mimo změny', function () {
    $id = companyWithStoredTimezone('Etc/UTC');
    $company = CompanyContext::run($id, fn () => Company::query()->findOrFail($id));

    expect($company->timezone->name)->toBe('Etc/UTC');

    $company->name = 'Hájek a syn';

    expect($company->getDirty())->toBe(['name' => 'Hájek a syn']);
});

it('pásmo nenačtené v select je chyba, ne null', function () {
    $id = companyWithStoredTimezone('Europe/Prague');

    CompanyContext::run($id, fn () => Company::query()->select(['id', 'name'])->findOrFail($id)->timezone);
})->throws(LogicException::class, 'není načtené');

it('uložené pásmo se přečte beze změny a model se tím nezmění', function (string $timezone) {
    $id = companyWithStoredTimezone($timezone);
    $company = CompanyContext::run($id, fn () => Company::query()->findOrFail($id));

    expect($company->timezone->name)->toBe($timezone)
        ->and($company->getDirty())->toBe([]);
})->with([
    'kanonický název' => 'Europe/Prague',
    'alias, který databáze zná' => 'Etc/UTC',
]);

// Den firmy počítá SQL (`at time zone`) u útraty, událostí, briefingů i dokladů: název,
// se kterým databáze neumí počítat, nesmí do sloupce ani mimo model (#791).
it('databáze odmítne pásmo, se kterým neumí počítat', function (string $timezone) {
    $id = Companies::create('Hájek podlahy')->id;

    expect(fn () => app(Actions::class)->run(Actor::system($id), new SetRawTimezone($timezone)))
        ->toThrow(QueryException::class, 'companies_timezone_known');

    $stored = CompanyContext::run($id, fn () => DB::table('companies')->where('id', $id)->value('timezone'));

    expect($stored)->toBe('Europe/Prague');
})->with([
    'zpětně kompatibilní název, který Postgres v obrazu nezná' => 'Europe/Kiev',
    'název, který databáze pásem už nezná' => 'Canada/East-Saskatchewan',
    'neexistující pásmo' => 'Mars/Olympus_Mons',
]);

it('uložená zkratka místo pásma je při čtení chyba, ne tichý výpočet bez letního času', function () {
    $id = companyWithStoredTimezone('CET');

    CompanyContext::run($id, fn () => Company::query()->findOrFail($id)->timezone);
})->throws(UnexpectedValueException::class, 'CET');

it('jiná změna firmy po přečtení pásma ho při uložení nepřepíše', function () {
    $id = companyWithStoredTimezone('Etc/UTC');

    $result = app(Actions::class)->run(Actor::system($id), new ReadTimezoneAndRename('Hájek a syn'));
    $row = CompanyContext::run($id, fn () => DB::table('companies')->where('id', $id)->first(['name', 'timezone']));

    expect($result->data)->toBe(['timezone' => 'Etc/UTC'])
        ->and($row?->name)->toBe('Hájek a syn')
        ->and($row?->timezone)->toBe('Etc/UTC');
});
