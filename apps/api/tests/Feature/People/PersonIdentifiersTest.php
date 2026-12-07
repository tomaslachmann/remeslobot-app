<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Identifiers\IdentifierTaken;
use App\Domain\People\Roles\PersonRole;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\People;

it('člověk může mít víc identifikátorů a podle každého se najde', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jan Novák', '+420 777 123 456');

    $result = People::run($a, new AddPersonIdentifier($id, 'phone', '00420 602 333 444'));
    People::run($a, new AddPersonIdentifier($id, 'email', 'Jan@Novak.cz'));

    expect($result->data)->toEqual(['added' => true, 'version' => 2])
        ->and(People::load($a, $id)['identifiers'])->toBe(['email:jan@novak.cz', 'phone:+420602333444', 'phone:+420777123456'])
        ->and(People::load($a, $id)['person']->version)->toBe(3)
        ->and(People::messageFrom($a, '602 333 444'))->toBe($id);
});

it('identifikátor, který člověk už má, nepřidá znovu', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jan Novák', '+420 777 123 456');
    $eventCount = count(People::events($a));

    expect(People::run($a, new AddPersonIdentifier($id, 'phone', '777 123 456'))->data)->toEqual(['added' => false, 'version' => 1])
        ->and(People::events($a))->toHaveCount($eventCount);
});

it('jiný e-mail než neověřený neověřený nepotvrdí: zůstane, nový je identifikátor a výsledek confirmed nenese (#1563)', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jan Novák', '+420 777 123 456');
    People::run($a, new RecordUnverifiedContact($id, null, ['email' => 'stary@novak.cz']));

    $result = People::run($a, new AddPersonIdentifier($id, 'email', 'novy@novak.cz'));
    $loaded = People::load($a, $id);

    expect($result->data)->not->toHaveKey('confirmed')
        ->and($result->data['added'])->toBeTrue()
        ->and($loaded['identifiers'])->toBe(['email:novy@novak.cz', 'phone:+420777123456'])
        ->and($loaded['person']->unverified_contacts)->toBe(['email' => 'stary@novak.cz']);
});

it('číslo jiného člověka nepřepíše: odmítnutí s jeho vlastníkem a nic se nezmění', function () {
    [$a] = Companies::two();
    $jan = People::create($a, 'Jan Novák', '+420 777 123 456');
    $petr = People::create($a, 'Petr Novák', '+420 777 654 321');

    $result = People::run($a, new AddPersonIdentifier($petr, 'phone', '777123456'));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toEqual(['code' => IdentifierTaken::CODE, 'type' => 'phone', 'owner_person_id' => $jan])
        ->and($result->reason)->toBe('Identifikátor druhu phone už patří jinému člověku.')
        ->and(People::load($a, $petr)['identifiers'])->toBe(['phone:+420777654321'])
        ->and(People::load($a, $petr)['person']->version)->toBe(1)
        ->and(People::messageFrom($a, '777123456'))->toBe($jan);
});

it('založení člověka s cizím číslem odmítne a nevznikne nikdo', function () {
    [$a] = Companies::two();
    People::create($a, 'Jan Novák', '+420 777 123 456');

    $result = People::run($a, new CreatePerson('Jan Novák ml.', roles: [PersonRole::Customer], identifiers: [
        ['type' => 'email', 'value' => 'jan@novak.cz'],
        ['type' => 'phone', 'value' => '777123456'],
    ]));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe(IdentifierTaken::CODE)
        ->and(People::count($a))->toBe(1)
        ->and(People::count($a, 'person_identifiers'))->toBe(1);
});

it('stejný identifikátor dvakrát v jednom založení uloží jednou', function () {
    [$a] = Companies::two();

    $id = People::run($a, new CreatePerson('Jan', identifiers: [
        ['type' => 'phone', 'value' => '+420 777 123 456'],
        ['type' => 'phone', 'value' => '777123456'],
    ]))->data['person_id'];

    expect(People::load($a, (string) $id)['identifiers'])->toBe(['phone:+420777123456']);
});

it('databáze odmítne druhý řádek se stejným identifikátorem ve firmě i mimo akce modulu', function () {
    [$a] = Companies::two();
    $jan = People::create($a, 'Jan Novák', '+420 777 123 456');

    expect(fn () => People::run($a, new InsertRow('person_identifiers', [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'person_id' => $jan,
        'type' => 'phone',
        'value_normalized' => '+420777123456',
    ])))->toThrow(QueryException::class, 'person_identifiers_company_id_type_value_normalized_unique');
});

it('odmítnutí není konečné: stejný příkaz se stejným klíčem se provede znovu, nepřehraje se', function () {
    [$a] = Companies::two();
    People::create($a, 'Jan Novák', '+420 777 123 456');
    $petr = People::create($a, 'Petr Novák', '+420 777 654 321');
    $command = new AddPersonIdentifier($petr, 'phone', '777123456');

    $first = app(Actions::class)->run(Actor::system($a->id), $command, 'klic-1');
    $second = app(Actions::class)->run(Actor::system($a->id), $command, 'klic-1');

    expect([$first->outcome, $second->outcome])->toBe([Outcome::Rejected, Outcome::Rejected])
        ->and($second->replayed)->toBeFalse()
        ->and($second->invocationId)->not->toBe($first->invocationId);
});
