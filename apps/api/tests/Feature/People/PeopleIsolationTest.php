<?php

use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\AddPersonRole;
use App\Domain\People\PersonLookup;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Firmy;
use Tests\Support\People;

it('firma A nezmění člověka firmy B: jeho ID u ní neexistuje (404)', function () {
    [$a, $b] = Firmy::dve();
    $clovekB = People::create($b, 'Jan Novák', '+420 777 123 456');

    expect(fn () => People::run($a, new AddPersonRole($clovekB, PersonRole::Colleague)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => People::run($a, new AddPersonIdentifier($clovekB, 'phone', '602111222')))->toThrow(ModelNotFoundException::class)
        ->and(People::load($b, $clovekB))->toMatchArray(['roles' => ['customer'], 'identifiers' => ['phone:+420777123456']]);
});

it('firma B nevidí lidi, role ani identifikátory firmy A', function () {
    [$a, $b] = Firmy::dve();
    People::create($a, 'Jan Novák', '+420 777 123 456');

    expect(People::count($b))->toBe(0)
        ->and(People::count($b, 'person_roles'))->toBe(0)
        ->and(People::count($b, 'person_identifiers'))->toBe(0)
        ->and(CompanyContext::run($b->id, fn () => app(PersonLookup::class)->byIdentifier('phone', '777123456')))->toBeNull()
        ->and(People::count($a))->toBe(1);
});

it('stejné číslo ve dvou firmách jsou dva lidé a zpráva v B se nepřiřadí člověku z A', function () {
    [$a, $b] = Firmy::dve();
    $clovekA = People::create($a, 'Jan Novák', '+420 777 123 456');

    $clovekB = People::messageFrom($b, '777123456');

    expect($clovekB)->not->toBe($clovekA)
        ->and(People::load($b, $clovekB)['roles'])->toBe(['customer'])
        ->and(People::messageFrom($a, '777123456'))->toBe($clovekA);
});

it('složený cizí klíč odmítne roli i identifikátor s odkazem na člověka jiné firmy', function (string $tabulka, array $radek) {
    [$a, $b] = Firmy::dve();
    $clovekB = People::create($b, 'Jan Novák', '+420 777 123 456');

    expect(fn () => People::run($a, new VlozRadek($tabulka, [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'person_id' => $clovekB,
        ...$radek,
    ])))->toThrow(QueryException::class, 'foreign key');
})->with([
    'role' => ['person_roles', ['role' => 'customer']],
    'identifikátor' => ['person_identifiers', ['type' => 'phone', 'value_normalized' => '+420602111222']],
]);

it('ID, které není UUID, je 404, ne chyba databáze', function (string $id) {
    [$a] = Firmy::dve();

    expect(fn () => People::run($a, new AddPersonRole($id, PersonRole::Colleague)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => People::run($a, new AddPersonIdentifier($id, 'phone', '602111222')))->toThrow(ModelNotFoundException::class);
})->with(['neni-uuid', '', '1; drop table persons']);
