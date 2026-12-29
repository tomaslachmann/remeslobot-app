<?php

use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Names\NameForms;
use App\Domain\People\Person;
use App\Domain\People\PersonLookup;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\People;

/*
 * Krátké jméno, iniciála a tvary od modelu (#458): akce je jen uloží, nic neodvozují. Tvary na
 * pozadí nepřepíšou nic novějšího, člověk bez jména událost pojmenování nemá.
 */

function horakovaForms(array $override = []): array
{
    return ['short_name' => 'Horáková', 'initial' => 'H', 'genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou', ...$override];
}

it('člověk se jménem bez tvarů nic neodvozuje: krátké jméno, iniciála i tvary chybí', function () {
    [$a] = Companies::two();

    $person = People::load($a, People::create($a, 'Jana Horáková', '+420 777 123 456'))['person'];

    expect($person->only(['short_name', 'initial', 'name_forms']))->toBe(['short_name' => null, 'initial' => null, 'name_forms' => null]);
});

it('událost pojmenování má jen člověk se jménem', function (?string $name, array $events) {
    [$a] = Companies::two();

    People::run($a, new CreatePerson($name, roles: [PersonRole::Customer]));

    expect(array_intersect(array_column(People::events($a), 'type'), ['person.named']))->toHaveCount(count($events));
})->with([
    'se jménem' => ['Jana Horáková', ['person.named']],
    'bez jména' => [null, []],
    'jen mezery' => ['  ', []],
]);

it('neznámé číslo založí člověka bez události pojmenování', function () {
    [$a] = Companies::two();

    People::messageFrom($a, '+420 777 123 456');

    expect(array_column(People::events($a), 'type'))->not->toContain('person.named');
});

it('zápis tvarů uloží přesně to, co dodal model, a posune verzi', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'SVJ Lipová 12', '+420 777 123 456');
    $forms = ['short_name' => 'SVJ Lipová', 'initial' => 'S', 'genitive' => 'SVJ Lipová', 'dative' => 'SVJ Lipová', 'accusative' => 'SVJ Lipová', 'instrumental' => 'SVJ Lipová'];

    expect(People::run($a, new RecordPersonNameForms($id, $forms))->data)->toEqual(['recorded' => true, 'version' => 2]);
    $person = People::load($a, $id)['person'];

    expect($person->short_name)->toBe('SVJ Lipová')->and($person->initial)->toBe('S')
        ->and($person->name_forms)->toEqual(['genitive' => 'SVJ Lipová', 'dative' => 'SVJ Lipová', 'accusative' => 'SVJ Lipová', 'instrumental' => 'SVJ Lipová'])
        ->and(array_slice(People::events($a), -1))->toBe([['type' => 'person.name_forms_recorded', 'aggregate_id' => $id, 'payload' => []]]);
});

it('tvary od modelu, které přijdou po přejmenování, nic nepřepíšou', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');
    People::run($a, new NamePerson($id, 'Jana Dvořáková', horakovaForms(['short_name' => 'Dvořáková', 'initial' => 'D'])));

    $late = People::run($a, new RecordPersonNameForms($id, horakovaForms()));

    expect($late->data['recorded'])->toBeFalse()
        ->and(People::load($a, $id)['person']->short_name)->toBe('Dvořáková');
});

it('tvary na pozadí nepřepíšou opravu řemeslníka větou', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Josef Malý', '+420 777 123 456');
    People::run($a, new NamePerson($id, null, horakovaForms(['short_name' => 'Pepa', 'initial' => 'P'])));

    expect(People::run($a, new RecordPersonNameForms($id, horakovaForms()))->data['recorded'])->toBeFalse()
        ->and(People::load($a, $id)['person']->short_name)->toBe('Pepa');
});

it('tvary na pozadí se k člověku bez jména nevrátí (pozdní odpověď po výmazu #296)', function () {
    [$a] = Companies::two();
    $id = People::messageFrom($a, '+420 777 123 456');

    $late = People::run($a, new RecordPersonNameForms($id, horakovaForms()));

    expect($late->data['recorded'])->toBeFalse()
        ->and(People::load($a, $id)['person']->short_name)->toBeNull()
        ->and(array_column(People::events($a), 'type'))->not->toContain('person.name_forms_recorded');
});

it('pojmenování zapíše událost tvarů a posune verzi', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');

    $result = People::run($a, new NamePerson($id, null, horakovaForms()));

    expect($result->data['version'])->toBe(2)
        ->and(People::load($a, $id)['person']->version)->toBe(2)
        ->and(array_slice(People::events($a), -1))->toBe([['type' => 'person.name_forms_recorded', 'aggregate_id' => $id, 'payload' => []]]);
});

it('stejné jméno událost pojmenování znovu nezapíše a mezery kolem jména se neuloží', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');

    People::run($a, new NamePerson($id, '  Jana Horáková ', horakovaForms()));

    expect(People::load($a, $id)['person']->display_name)->toBe('Jana Horáková')
        ->and(array_keys(array_column(People::events($a), 'type'), 'person.named'))->toHaveCount(1);
});

it('výsledek jmenuje starý a nový stav, člověka bez jména identifikátorem', function () {
    [$a] = Companies::two();
    $id = People::messageFrom($a, '+420 777 123 456');

    $named = People::run($a, new NamePerson($id, 'Jana Horáková', horakovaForms()))->data;
    $renamed = People::run($a, new NamePerson($id, 'Jana Dvořáková', horakovaForms(['short_name' => 'Dvořáková'])))->data;

    expect([$named['before'], $named['after']])->toBe(['+420 777 123 456', 'Jana Horáková (krátce Horáková)'])
        ->and([$renamed['before'], $renamed['after']])->toBe(['Jana Horáková (krátce Horáková)', 'Jana Dvořáková (krátce Dvořáková)']);
});

it('člověk se ukáže identifikátorem, který dostal první, ať je v tabulce kdekoli', function () {
    [$a] = Companies::two();
    $this->travelTo('2026-11-05 12:00');
    $phoneLater = People::create($a, null, '+420 777 123 456');
    $this->travelTo('2026-11-04 12:00');
    People::run($a, new AddPersonIdentifier($phoneLater, 'email', 'jana@example.cz'));
    $phoneFirst = People::create($a, null, '+420 777 123 457');
    $this->travelTo('2026-11-05 12:00');
    People::run($a, new AddPersonIdentifier($phoneFirst, 'email', 'eva@example.cz'));

    $shown = CompanyContext::run($a->id, fn () => Person::query()->with('identifiers')->findMany([$phoneLater, $phoneFirst])->keyBy('id')->map->shownIdentifier());

    expect($shown[$phoneLater])->toBe('jana@example.cz')
        ->and($shown[$phoneFirst])->toBe('+420 777 123 457');
});

it('přejmenování změní jméno i tvary a zapíše událost pojmenování; oprava tvaru jméno nechá', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');

    People::run($a, new NamePerson($id, 'Jana Dvořáková', horakovaForms(['short_name' => 'Dvořáková'])));
    $renamed = People::load($a, $id)['person'];
    $named = count(array_keys(array_column(People::events($a), 'type'), 'person.named'));
    People::run($a, new NamePerson($id, null, horakovaForms(['short_name' => 'Janička'])));
    $corrected = People::load($a, $id)['person'];

    expect([$renamed->display_name, $renamed->short_name])->toBe(['Jana Dvořáková', 'Dvořáková'])
        ->and($named)->toBe(2)
        ->and([$corrected->display_name, $corrected->short_name])->toBe(['Jana Dvořáková', 'Janička'])
        ->and(array_keys(array_column(People::events($a), 'type'), 'person.named'))->toHaveCount(2);
});

it('člověka bez jména nejde opravit jen tvary (person_has_no_name)', function () {
    [$a] = Companies::two();
    $id = People::messageFrom($a, '+420 777 123 456');

    $result = People::run($a, new NamePerson($id, null, horakovaForms()));

    expect($result->rejectionCode('x'))->toBe('person_has_no_name')
        ->and(People::load($a, $id)['person']->short_name)->toBeNull();
});

it('tvary mimo tvar akce odmítne a nic nezapíše (invalid_name_forms)', function (array $override) {
    [$a] = Companies::two();
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');

    $result = People::run($a, new NamePerson($id, null, horakovaForms($override)));

    expect($result->rejectionCode('x'))->toBe('invalid_name_forms')
        ->and(People::load($a, $id)['person']->short_name)->toBeNull();
})->with([
    'prázdný pád' => [['dative' => '  ']],
    'příliš dlouhé' => [['short_name' => str_repeat('a', NameForms::MAX_LENGTH + 1)]],
    'iniciála má víc než dva grafémy' => [['initial' => 'Hor']],
    'iniciála má dva grafémy, ale nevejde se do sloupce' => [['initial' => 'S'.str_repeat("\u{030C}", 17)]],
    'řídicí znak v krátkém jménu' => [['short_name' => "Horá\nková"]],
]);

it('nové jméno s řídicím znakem odmítne a nic nezapíše (invalid_name_forms)', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');

    $result = People::run($a, new NamePerson($id, "Jana\n Dvořáková", horakovaForms()));

    expect($result->rejectionCode('x'))->toBe('invalid_name_forms')
        ->and(People::load($a, $id)['person']->display_name)->toBe('Jana Horáková');
});

it('NUL v hodnotě od modelu není tvar', function () {
    expect(NameForms::fromModel(horakovaForms(['dative' => "Horák\0ové"])))->toBeNull()
        ->and(NameForms::storable("Jana\0"))->toBeFalse();
});

it('iniciála smí být i dvojznak a složené písmeno', function (string $initial) {
    expect(NameForms::fromModel(horakovaForms(['initial' => $initial]))?->initial)->toBe($initial);
})->with(['Ch', 'Š', "S\u{030C}"]);

it('identifikátor se ukáže čitelně a hledání bez druhu najde přesnou shodu', function () {
    [$a] = Companies::two();
    $id = People::create($a, null, '+420 777 123 456');

    CompanyContext::run($a->id, function () use ($id) {
        $types = app(IdentifierTypes::class);
        $lookup = app(PersonLookup::class);

        expect($types->get('phone')->shown($types->identify('phone', '777 123 456')->value))->toBe('+420 777 123 456')
            ->and($types->get('email')->shown($types->identify('email', ' A@B.cz ')->value))->toBe('a@b.cz')
            ->and($lookup->byAnyIdentifier('777123456')?->id)->toBe($id)
            ->and($lookup->byAnyIdentifier('Jana Horáková'))->toBeNull()
            ->and($lookup->byAnyIdentifier('+420 603 118 427'))->toBeNull();
    });
});

it('rod patří ke jménu: přejmenování starý zruší, oprava tvarů bez rodu ho nechá', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jana Horáková', '+420 777 123 456');
    $gender = fn (): ?string => People::load($a, $id)['person']->gender?->value;

    People::run($a, new NamePerson($id, null, horakovaForms(['gender' => 'female'])));
    $known = $gender();
    People::run($a, new NamePerson($id, null, horakovaForms(['short_name' => 'Janička', 'gender' => 'unknown'])));
    $corrected = $gender();
    People::run($a, new NamePerson($id, 'Saša Horák', horakovaForms(['gender' => 'unknown'])));
    $renamed = $gender();
    People::run($a, new NamePerson($id, 'Petr Horák', horakovaForms(['gender' => 'male'])));

    expect([$known, $corrected, $renamed, $gender()])->toBe(['female', 'female', null, 'male']);
});
