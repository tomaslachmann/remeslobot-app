<?php

use App\Domain\People\Actions\AddPersonRole;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\PersonKind;
use App\Domain\People\Roles\PersonRole;
use Illuminate\Support\Facades\DB;
use Tests\Support\Firmy;
use Tests\Support\People;

it('když se přidá druhá role (zákazník i kolega), oba vztahy platí', function () {
    [$a] = Firmy::dve();
    $id = People::create($a, 'Jan Novák', '+420 777 123 456');

    $vysledek = People::run($a, new AddPersonRole($id, PersonRole::Colleague));

    expect($vysledek->data)->toEqual(['added' => true, 'version' => 2])
        ->and(People::load($a, $id)['roles'])->toBe(['colleague', 'customer'])
        ->and(array_slice(People::events($a), -1))->toBe([
            ['type' => 'person.role_added', 'aggregate_id' => $id, 'payload' => ['role' => 'colleague']],
        ]);
});

it('roli, kterou člověk už má, nepřidá znovu a verzi neposune', function () {
    [$a] = Firmy::dve();
    $id = People::create($a, 'Jan Novák', '+420 777 123 456');
    $pocetUdalosti = count(People::events($a));

    expect(People::run($a, new AddPersonRole($id, PersonRole::Customer))->data)->toEqual(['added' => false, 'version' => 1])
        ->and(People::load($a, $id)['roles'])->toBe(['customer'])
        ->and(People::events($a))->toHaveCount($pocetUdalosti);
});

it('založí firmu i člověka bez identifikátoru s více rolemi najednou', function () {
    [$a] = Firmy::dve();

    $id = People::run($a, new CreatePerson('  Stavebniny Kolář  ', PersonKind::Organization, [PersonRole::Shop, PersonRole::Accountant, PersonRole::Shop]))->data['person_id'];
    $firma = People::load($a, (string) $id);

    expect($firma['person']->display_name)->toBe('Stavebniny Kolář')
        ->and($firma['person']->kind)->toBe(PersonKind::Organization)
        ->and($firma['roles'])->toBe(['accountant', 'shop'])
        ->and($firma['identifiers'])->toBe([])
        ->and(array_column(People::events($a), 'type'))->toBe(['person.created', 'person.role_added', 'person.role_added']);
});

it('prázdné jméno uloží jako neznámé', function () {
    [$a] = Firmy::dve();

    $id = People::run($a, new CreatePerson('   ', roles: [PersonRole::Customer]))->data['person_id'];

    expect(People::load($a, (string) $id)['person']->display_name)->toBeNull();
});

it('hodnoty v kódu a CHECK v databázi se shodují', function (string $constraint, array $values) {
    $check = (string) DB::scalar('select pg_get_constraintdef(oid) from pg_constraint where conname = ?', [$constraint]);
    preg_match_all("/'([^']+)'/", $check, $inDatabase);

    expect($inDatabase[1])->toEqualCanonicalizing($values);
})->with([
    'role' => fn () => ['person_roles_role_check', array_column(PersonRole::cases(), 'value')],
    'druh člověka' => fn () => ['persons_kind_check', array_column(PersonKind::cases(), 'value')],
    'druh identifikátoru' => fn () => ['person_identifiers_type_check', app(IdentifierTypes::class)->names()],
]);
