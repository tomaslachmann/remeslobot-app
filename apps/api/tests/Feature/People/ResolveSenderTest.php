<?php

use App\Domain\Actions\Outcome;
use App\Domain\People\Actions\ResolveSender;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\PersonLookup;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\People;

it('když přijde zpráva z čísla, které už má člověk, přiřadí se k němu', function () {
    [$a] = Companies::two();
    $jan = People::create($a, 'Jan Novák', '+420 777 123 456');
    $eventCount = count(People::events($a));

    $result = People::run($a, new ResolveSender('phone', '777123456'));

    expect($result->data)->toEqual(['person_id' => $jan, 'created' => false])
        ->and(People::count($a))->toBe(1)
        ->and(People::events($a))->toHaveCount($eventCount);
});

it('číslo kolegy se přiřadí kolegovi a zákazníkem se nestane', function () {
    [$a] = Companies::two();
    $colleague = People::create($a, 'Petr', '+420 602 111 222', [PersonRole::Colleague]);

    expect(People::messageFrom($a, '602111222'))->toBe($colleague)
        ->and(People::load($a, $colleague)['roles'])->toBe(['colleague']);
});

it('když přijde z neznámého čísla, vznikne nový člověk v roli zákazníka', function () {
    [$a] = Companies::two();

    $result = People::run($a, new ResolveSender('phone', '+420 731 000 111'));
    $new = People::load($a, (string) $result->data['person_id']);

    expect($result->data['created'])->toBeTrue()
        ->and($new['roles'])->toBe(['customer'])
        ->and($new['identifiers'])->toBe(['phone:+420731000111'])
        ->and($new['person']->display_name)->toBeNull()
        ->and($new['person']->version)->toBe(1)
        // Další zpráva z téhož čísla už nikoho nezaloží.
        ->and(People::messageFrom($a, '731 000 111'))->toBe($new['person']->id)
        ->and(People::count($a))->toBe(1);
});

it('nový člověk z neznámého čísla zapíše události bez čísla v logu', function () {
    [$a] = Companies::two();

    $id = People::messageFrom($a, '+420 731 000 111');
    $events = People::events($a);
    $identifier = CompanyContext::run($a->id, fn () => app(PersonLookup::class)->byIdentifier('phone', '731000111')?->identifiers()->value('id'));

    expect($events)->toEqual([
        ['type' => 'person.created', 'aggregate_id' => $id, 'payload' => ['kind' => 'individual']],
        ['type' => 'person.role_added', 'aggregate_id' => $id, 'payload' => ['role' => 'customer']],
        ['type' => 'person.identifier_added', 'aggregate_id' => $id, 'payload' => ['identifier_id' => $identifier, 'type' => 'phone']],
    ])->and($events)->toContainNoPersonalData(['+420 731 000 111']);
});

it('když mají dva lidé stejné jméno a různá čísla, zůstanou dva', function () {
    [$a] = Companies::two();
    $first = People::create($a, 'Jan Novák', '+420 777 123 456');
    $second = People::create($a, 'Jan Novák', '+420 777 654 321');

    expect($first)->not->toBe($second)
        ->and(People::count($a))->toBe(2)
        ->and(People::messageFrom($a, '777123456'))->toBe($first)
        ->and(People::messageFrom($a, '777654321'))->toBe($second)
        ->and(People::count($a))->toBe(2);
});

it('e-mail páruje bez ohledu na velikost písmen a okolní mezery, jinak jen přesnou shodou', function () {
    [$a] = Companies::two();
    $jan = People::run($a, new ResolveSender('email', 'jan.novak@example.cz'))->data['person_id'];

    expect(People::run($a, new ResolveSender('email', '  Jan.Novak@Example.CZ '))->data)->toEqual(['person_id' => $jan, 'created' => false])
        ->and(People::run($a, new ResolveSender('email', 'jan.novak@example.com'))->data['created'])->toBeTrue()
        ->and(People::count($a))->toBe(2);
});

it('neplatné číslo ani neznámý druh identifikátoru nikoho nezaloží: odmítnutí s kódem, ne výjimka', function (string $type, string $value, string $error) {
    [$a] = Companies::two();

    $result = People::run($a, new ResolveSender($type, $value));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toEqual(['code' => InvalidIdentifier::CODE, 'type' => $type])
        ->and($result->reason)->toBe($error)
        ->and(People::count($a))->toBe(0);
})->with([
    'skryté číslo' => ['phone', 'anonymous', 'Neplatný identifikátor druhu phone.'],
    'krátké číslo' => ['phone', '1234', 'Neplatný identifikátor druhu phone.'],
    'číslo ve větě' => ['phone', 'zavolej 777123456', 'Neplatný identifikátor druhu phone.'],
    'adresa bez domény' => ['email', 'jan.novak@', 'Neplatný identifikátor druhu email.'],
    'neznámý druh' => ['fax', '+420777123456', 'Neznámý druh identifikátoru fax.'],
]);
