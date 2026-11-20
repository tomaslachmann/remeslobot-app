<?php

use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\AddPersonRole;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\PersonLookup;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\People;

it('firma A nezmění člověka firmy B: jeho ID u ní neexistuje (404)', function () {
    [$a, $b] = Companies::two();
    $personB = People::create($b, 'Jan Novák', '+420 777 123 456');

    expect(fn () => People::run($a, new AddPersonRole($personB, PersonRole::Colleague)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => People::run($a, new AddPersonIdentifier($personB, 'phone', '602111222')))->toThrow(ModelNotFoundException::class)
        ->and(fn () => People::run($a, new RecordUnverifiedContact($personB, 'Karel Novák', ['phone' => '602111222'])))->toThrow(ModelNotFoundException::class)
        ->and(fn () => People::run($a, new SetContactRefusal($personB, true)))->toThrow(ModelNotFoundException::class)
        ->and(People::load($b, $personB))->toMatchArray(['roles' => ['customer'], 'identifiers' => ['phone:+420777123456']])
        ->and(People::load($b, $personB)['person']->contact_refused)->toBeFalse();
});

it('firma B nevidí lidi, role ani identifikátory firmy A', function () {
    [$a, $b] = Companies::two();
    People::create($a, 'Jan Novák', '+420 777 123 456');

    expect(People::count($b))->toBe(0)
        ->and(People::count($b, 'person_roles'))->toBe(0)
        ->and(People::count($b, 'person_identifiers'))->toBe(0)
        ->and(CompanyContext::run($b->id, fn () => app(PersonLookup::class)->byIdentifier('phone', '777123456')))->toBeNull()
        ->and(People::count($a))->toBe(1);
});

it('stejné číslo ve dvou firmách jsou dva lidé a zpráva v B se nepřiřadí člověku z A', function () {
    [$a, $b] = Companies::two();
    $personA = People::create($a, 'Jan Novák', '+420 777 123 456');

    $personB = People::messageFrom($b, '777123456');

    expect($personB)->not->toBe($personA)
        ->and(People::load($b, $personB)['roles'])->toBe(['customer'])
        ->and(People::messageFrom($a, '777123456'))->toBe($personA);
});

it('složený cizí klíč odmítne roli i identifikátor s odkazem na člověka jiné firmy', function (string $table, array $row) {
    [$a, $b] = Companies::two();
    $personB = People::create($b, 'Jan Novák', '+420 777 123 456');

    expect(fn () => People::run($a, new InsertRow($table, [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'person_id' => $personB,
        ...$row,
    ])))->toThrow(QueryException::class, 'foreign key');
})->with([
    'role' => ['person_roles', ['role' => 'customer']],
    'identifikátor' => ['person_identifiers', ['type' => 'phone', 'value_normalized' => '+420602111222']],
]);

it('ID, které není UUID, je 404, ne chyba databáze', function (string $id) {
    [$a] = Companies::two();

    expect(fn () => People::run($a, new AddPersonRole($id, PersonRole::Colleague)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => People::run($a, new AddPersonIdentifier($id, 'phone', '602111222')))->toThrow(ModelNotFoundException::class);
})->with(['neni-uuid', '', '1; drop table persons']);
