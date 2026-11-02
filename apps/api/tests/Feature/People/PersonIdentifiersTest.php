<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Identifiers\IdentifierTaken;
use App\Domain\People\Roles\PersonRole;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Firmy;
use Tests\Support\People;

it('člověk může mít víc identifikátorů a podle každého se najde', function () {
    [$a] = Firmy::dve();
    $id = People::create($a, 'Jan Novák', '+420 777 123 456');

    $vysledek = People::run($a, new AddPersonIdentifier($id, 'phone', '00420 602 333 444'));
    People::run($a, new AddPersonIdentifier($id, 'email', 'Jan@Novak.cz'));

    expect($vysledek->data)->toEqual(['added' => true, 'version' => 2])
        ->and(People::load($a, $id)['identifiers'])->toBe(['email:jan@novak.cz', 'phone:+420602333444', 'phone:+420777123456'])
        ->and(People::load($a, $id)['person']->version)->toBe(3)
        ->and(People::messageFrom($a, '602 333 444'))->toBe($id);
});

it('identifikátor, který člověk už má, nepřidá znovu', function () {
    [$a] = Firmy::dve();
    $id = People::create($a, 'Jan Novák', '+420 777 123 456');
    $pocetUdalosti = count(People::events($a));

    expect(People::run($a, new AddPersonIdentifier($id, 'phone', '777 123 456'))->data)->toEqual(['added' => false, 'version' => 1])
        ->and(People::events($a))->toHaveCount($pocetUdalosti);
});

it('číslo jiného člověka nepřepíše: odmítnutí s jeho vlastníkem a nic se nezmění', function () {
    [$a] = Firmy::dve();
    $jan = People::create($a, 'Jan Novák', '+420 777 123 456');
    $petr = People::create($a, 'Petr Novák', '+420 777 654 321');

    $vysledek = People::run($a, new AddPersonIdentifier($petr, 'phone', '777123456'));

    expect($vysledek->outcome)->toBe(Outcome::Rejected)
        ->and($vysledek->data)->toEqual(['code' => IdentifierTaken::CODE, 'type' => 'phone', 'owner_person_id' => $jan])
        ->and($vysledek->reason)->toBe('Identifikátor druhu phone už patří jinému člověku.')
        ->and(People::load($a, $petr)['identifiers'])->toBe(['phone:+420777654321'])
        ->and(People::load($a, $petr)['person']->version)->toBe(1)
        ->and(People::messageFrom($a, '777123456'))->toBe($jan);
});

it('založení člověka s cizím číslem odmítne a nevznikne nikdo', function () {
    [$a] = Firmy::dve();
    People::create($a, 'Jan Novák', '+420 777 123 456');

    $vysledek = People::run($a, new CreatePerson('Jan Novák ml.', roles: [PersonRole::Customer], identifiers: [
        ['type' => 'email', 'value' => 'jan@novak.cz'],
        ['type' => 'phone', 'value' => '777123456'],
    ]));

    expect($vysledek->outcome)->toBe(Outcome::Rejected)
        ->and($vysledek->data['code'])->toBe(IdentifierTaken::CODE)
        ->and(People::count($a))->toBe(1)
        ->and(People::count($a, 'person_identifiers'))->toBe(1);
});

it('stejný identifikátor dvakrát v jednom založení uloží jednou', function () {
    [$a] = Firmy::dve();

    $id = People::run($a, new CreatePerson('Jan', identifiers: [
        ['type' => 'phone', 'value' => '+420 777 123 456'],
        ['type' => 'phone', 'value' => '777123456'],
    ]))->data['person_id'];

    expect(People::load($a, (string) $id)['identifiers'])->toBe(['phone:+420777123456']);
});

it('databáze odmítne druhý řádek se stejným identifikátorem ve firmě i mimo akce modulu', function () {
    [$a] = Firmy::dve();
    $jan = People::create($a, 'Jan Novák', '+420 777 123 456');

    expect(fn () => People::run($a, new VlozRadek('person_identifiers', [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'person_id' => $jan,
        'type' => 'phone',
        'value_normalized' => '+420777123456',
    ])))->toThrow(QueryException::class, 'person_identifiers_company_id_type_value_normalized_unique');
});

it('odmítnutí není konečné: stejný příkaz se stejným klíčem se provede znovu, nepřehraje se', function () {
    [$a] = Firmy::dve();
    People::create($a, 'Jan Novák', '+420 777 123 456');
    $petr = People::create($a, 'Petr Novák', '+420 777 654 321');
    $prikaz = new AddPersonIdentifier($petr, 'phone', '777123456');

    $prvni = app(Actions::class)->run(Actor::system($a->id), $prikaz, 'klic-1');
    $druhy = app(Actions::class)->run(Actor::system($a->id), $prikaz, 'klic-1');

    expect([$prvni->outcome, $druhy->outcome])->toBe([Outcome::Rejected, Outcome::Rejected])
        ->and($druhy->replayed)->toBeFalse()
        ->and($druhy->invocationId)->not->toBe($prvni->invocationId);
});
