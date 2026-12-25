<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\NamePerson\NamePersonTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Roles\PersonRole;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\People;

/*
 * Nástroj `name_person` (#458): řemeslník větou člověka pojmenuje, přejmenuje, nebo opraví tvar.
 * Model pošle jméno i tvary ve volání a kód je uloží. Zapíše jen člověka určeného jistě (`person_id`,
 * celé jméno, identifikátor); část jména vrátí kandidáty, i když je jediný.
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

afterEach(fn () => Turns::repairInserts());

function dvorakovaInput(array $override = []): array
{
    return ['short_name' => 'Dvořáková', 'initial' => 'D', 'genitive' => 'Dvořákové', 'dative' => 'Dvořákové', 'accusative' => 'Dvořákovou', 'instrumental' => 'Dvořákovou', ...$override];
}

/** Tah, ve kterém model zavolá `name_person`; vrátí výsledek pro model. */
function namePersonCall(Appointments $scene, array $input): array
{
    $model = TradesmanTurns::ask($scene, 'Jana se přejmenovala.', [Reply::withToolCall(NamePersonTool::NAME, $input, id: 'call_name'), Reply::withText('Hotovo.')]);
    $result = ReplyTurns::toolResult($model, 'call_name');

    return ['text' => $result->content, 'error' => $result->isError];
}

/** Kandidáti z výsledku nástroje pro model. */
function namePersonCandidates(array $result): array
{
    return json_decode(explode("\n\n", $result['text'])[0], true)['body']['candidates'];
}

it('přejmenuje člověka podle celého jména, uloží tvary od modelu a výsledek jmenuje starý a nový stav', function () {
    $scene = Appointments::scene();
    $id = People::create($scene->company, 'Jana Horáková', '+420777555444');

    $result = namePersonCall($scene, ['name' => ' Jana Horáková ', 'display_name' => 'Jana Dvořáková', ...dvorakovaInput()]);
    $person = People::load($scene->company, $id)['person'];

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toStartWith('Uloženo: Jana Horáková → Jana Dvořáková (krátce Dvořáková).')
        ->and($person->display_name)->toBe('Jana Dvořáková')
        ->and($person->short_name)->toBe('Dvořáková')
        ->and($person->initial)->toBe('D')
        ->and($person->name_forms['accusative'])->toBe('Dvořákovou');
});

it('uloží oslovení, které řekl řemeslník; bez pole ho nechá, prázdné nebo nové jméno ho zruší (#56)', function () {
    $scene = Appointments::scene();
    $id = People::create($scene->company, 'Jan Novák', '+420777555444');
    $forms = ['short_name' => 'Novák', 'initial' => 'N', 'genitive' => 'Nováka', 'dative' => 'Novákovi', 'accusative' => 'Nováka', 'instrumental' => 'Novákem'];
    $vocative = fn (): ?string => People::load($scene->company, $id)['person']->vocative;

    $before = $vocative();
    $set = namePersonCall($scene, ['name' => 'Jan Novák', ...$forms, 'vocative' => ' pane Nováku ']);
    $saved = $vocative();
    namePersonCall($scene, ['name' => 'Jan Novák', ...$forms]);
    $kept = $vocative();
    $tooLong = namePersonCall($scene, ['name' => 'Jan Novák', ...$forms, 'vocative' => str_repeat('a', 41)]);
    $control = namePersonCall($scene, ['name' => 'Jan Novák', ...$forms, 'vocative' => "pane\nNováku"]);
    $rejected = $vocative();
    $cleared = namePersonCall($scene, ['name' => 'Jan Novák', ...$forms, 'vocative' => '']);
    $afterClear = $vocative();
    namePersonCall($scene, ['name' => 'Jan Novák', ...$forms, 'vocative' => 'pane Nováku']);
    $rename = namePersonCall($scene, ['name' => 'Jan Novák', 'display_name' => 'Jan Dvořák', ...$forms]);

    $renamed = $vocative();
    namePersonCall($scene, ['name' => 'Jan Dvořák', 'display_name' => 'Jan Novák', ...$forms, 'vocative' => 'pane Nováku']);

    expect([$before, $saved, $kept, $rejected, $renamed, $vocative()])->toBe([null, 'pane Nováku', 'pane Nováku', 'pane Nováku', null, 'pane Nováku'])
        ->and($afterClear)->toBeNull()
        ->and($set['text'])->toStartWith('Uloženo: Jan Novák → Jan Novák (krátce Novák, oslovení „pane Nováku“).')
        ->and([$tooLong['error'], $control['error'], $cleared['error']])->toBe([true, true, false])
        ->and($rename['text'])->toContain('S novým jménem se zrušilo potvrzené oslovení zákazníka')
        ->and([$set['text'], $cleared['text']])->each->not->toContain('se zrušilo potvrzené oslovení')
        ->and($control['text'])->toContain('Neuloženo: Oslovení musí být krátké')
        ->and($cleared['text'])->toStartWith('Uloženo: Jan Novák (krátce Novák, oslovení „pane Nováku“) → Jan Novák (krátce Novák).');
});

it('oprava bez nového jména jméno nechá', function () {
    $scene = Appointments::scene();
    $id = People::create($scene->company, 'Josef Malý', '+420777555444');

    $result = namePersonCall($scene, ['name' => 'Josef Malý', ...dvorakovaInput(['short_name' => 'Pepa', 'initial' => 'P'])]);
    $person = People::load($scene->company, $id)['person'];

    expect([$person->display_name, $person->short_name])->toBe(['Josef Malý', 'Pepa'])
        ->and($result['text'])->toStartWith('Uloženo: Josef Malý → Josef Malý (krátce Pepa).');
});

it('část jména nikoho nepřepíše: vrátí kandidáta i pro jednoho člověka, zápis až s person_id', function () {
    $scene = Appointments::scene();
    $marie = People::create($scene->company, 'Marie Nováková', '+420777555444');

    $result = namePersonCall($scene, ['name' => 'Nováková', 'display_name' => 'Karel Novák', ...dvorakovaInput()]);
    $untouched = People::load($scene->company, $marie)['person'];

    expect(array_column(namePersonCandidates($result), 'person_id'))->toBe([$marie])
        ->and([$untouched->display_name, $untouched->short_name])->toBe(['Marie Nováková', null]);

    BlindFake::knows($marie, 'kandidát z výsledku první zprávy; druhý tah je samostatný, z paměti ho bere ToolMemoryPeopleTest');
    $saved = namePersonCall($scene, ['name' => 'Nováková', 'person_id' => $marie, 'display_name' => 'Karel Novák', ...dvorakovaInput()]);

    expect(People::load($scene->company, $marie)['person']->display_name)->toBe('Karel Novák')
        ->and($saved['text'])->toStartWith('Uloženo: Marie Nováková → Karel Novák');
});

it('jméno, které není přesné, vrátí kandidáta a nic nezapíše', function (string $name) {
    $scene = Appointments::scene();
    $id = People::create($scene->company, 'Jana Horáková', '+420777555444');

    $result = namePersonCall($scene, ['name' => $name, 'display_name' => 'Jana Dvořáková', ...dvorakovaInput()]);
    $person = People::load($scene->company, $id)['person'];

    expect(array_column(namePersonCandidates($result), 'person_id'))->toBe([$id])
        ->and($result['text'])->toContain('Nic se neuložilo')
        ->and([$person->display_name, $person->short_name])->toBe(['Jana Horáková', null]);
})->with([
    'jiná velikost písmen' => ['jana horáková'],
    'část jména' => ['Horáková'],
]);

it('přesný identifikátor vyhraje nad částí cizího jména', function () {
    $scene = Appointments::scene();
    $garage = People::create($scene->company, 'Servis 777555444', '+420602111222');
    $owner = People::create($scene->company, null, '+420777555444');

    namePersonCall($scene, ['name' => '777555444', 'display_name' => 'Jana Dvořáková', ...dvorakovaInput()]);

    expect(People::load($scene->company, $owner)['person']->display_name)->toBe('Jana Dvořáková')
        ->and(People::load($scene->company, $garage)['person']->display_name)->toBe('Servis 777555444');
});

it('celé jméno, které je zároveň částí jiného, zápis neurčí', function () {
    $scene = Appointments::scene();
    $jana = People::create($scene->company, 'Jana Nováková', '+420777555444');
    People::create($scene->company, 'Jana Nováková ml.', '+420602111222');

    $result = namePersonCall($scene, ['name' => 'Jana Nováková', 'display_name' => 'Jana Dvořáková', ...dvorakovaInput()]);

    expect(namePersonCandidates($result))->toHaveCount(2)
        ->and(People::load($scene->company, $jana)['person']->short_name)->toBeNull();
});

it('kandidáti se stejným jménem se liší identifikátorem a počet dotazů na nich nezávisí', function () {
    $scene = Appointments::scene();
    $first = People::create($scene->company, 'Jana Nováková', '+420777555444');
    People::create($scene->company, 'Jana Nováková', '+420602111222');
    $queries = function () use ($scene): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = namePersonCall($scene, ['name' => 'Jana Nováková', ...dvorakovaInput()]);
        $count = count(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'person_identifiers')));
        DB::disableQueryLog();

        return [namePersonCandidates($result), $count];
    };

    [$two, $twoQueries] = $queries();
    People::create($scene->company, 'Jana Nováková', '+420602111333');
    [$three, $threeQueries] = $queries();

    expect(collect($two)->firstWhere('person_id', $first))->toEqual(['person_id' => $first, 'name' => 'Jana Nováková', 'short_name' => null, 'identifier' => '+420 777 555 444'])
        ->and($three)->toHaveCount(3)
        ->and($threeQueries)->toBe($twoQueries);
});

it('opravené krátké jméno člověka najde jako kandidáta', function () {
    $scene = Appointments::scene();
    $id = People::create($scene->company, 'Josef Malý', '+420777555444');
    People::run($scene->company, new NamePerson($id, null, dvorakovaInput(['short_name' => 'Pepa', 'initial' => 'P'])));

    $result = namePersonCall($scene, ['name' => 'Pepa', 'display_name' => 'Josef Veliký', ...dvorakovaInput()]);

    expect(namePersonCandidates($result))->toEqual([['person_id' => $id, 'name' => 'Josef Malý', 'short_name' => 'Pepa', 'identifier' => '+420 777 555 444']])
        ->and(People::load($scene->company, $id)['person']->display_name)->toBe('Josef Malý');
});

it('obnovený tah po pádu před výsledkem nástroje vrátí původní výsledek, ne „nikoho takového“', function () {
    $scene = Appointments::scene();
    $id = People::create($scene->company, 'Jana Horáková', '+420777555444');
    $model = FakeModel::swap([Reply::withToolCall(NamePersonTool::NAME, ['name' => 'Jana Horáková', 'display_name' => 'Jana Dvořáková', ...dvorakovaInput()], id: 'call_name'), Reply::withText('Hotovo.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'Jana se přejmenovala.']);

    expect(fn () => TradesmanTurns::run($scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    TradesmanTurns::run($scene);

    expect(ReplyTurns::toolResult($model, 'call_name')->content)->toStartWith('Uloženo: Jana Horáková → Jana Dvořáková')
        ->and(People::load($scene->company, $id)['person']->display_name)->toBe('Jana Dvořáková')
        ->and(array_keys(array_column(People::events($scene->company), 'type'), 'person.name_forms_recorded'))->toHaveCount(1);
});

it('člověka bez jména najde podle identifikátoru přesnou shodou', function (string $type, string $value, string $name, string $before) {
    $scene = Appointments::scene();
    $created = People::run($scene->company, new CreatePerson(null, roles: [PersonRole::Customer], identifiers: [['type' => $type, 'value' => $value]]));

    $result = namePersonCall($scene, ['name' => $name, 'display_name' => 'Jana Dvořáková', ...dvorakovaInput()]);

    expect(People::load($scene->company, $created->data['person_id'])['person']->display_name)->toBe('Jana Dvořáková')
        ->and($result['text'])->toStartWith("Uloženo: {$before} → Jana Dvořáková");
})->with([
    'telefon' => ['phone', '+420777555444', '777 555 444', '+420 777 555 444'],
    'e-mail' => ['email', 'jana@example.cz', 'JANA@example.cz', 'jana@example.cz'],
]);

it('víc lidí se stejným jménem vrátí na výběr a nic nezmění; pak platí person_id', function () {
    $scene = Appointments::scene();
    $jana = People::create($scene->company, 'Jana Nováková', '+420777555444');
    $marie = People::create($scene->company, 'Marie Nováková', '+420602111222', [PersonRole::Customer]);

    $result = namePersonCall($scene, ['name' => 'Nováková', 'display_name' => 'Jana Dvořáková', ...dvorakovaInput()]);

    expect(array_column(namePersonCandidates($result), 'person_id'))->toEqualCanonicalizing([$jana, $marie])
        ->and(People::load($scene->company, $jana)['person']->short_name)->toBeNull();

    BlindFake::knows($marie, 'kandidát z výsledku první zprávy; druhý tah je samostatný, z paměti ho bere ToolMemoryPeopleTest');
    namePersonCall($scene, ['name' => 'Nováková', 'person_id' => $marie, 'display_name' => 'Marie Dvořáková', ...dvorakovaInput()]);

    expect(People::load($scene->company, $marie)['person']->display_name)->toBe('Marie Dvořáková')
        ->and(People::load($scene->company, $jana)['person']->display_name)->toBe('Jana Nováková');
});

it('neznámé jméno ani cizí ID nikoho nezmění', function (array $input, string $expected) {
    $scene = Appointments::scene();
    $id = People::create($scene->company, 'Jana Horáková', '+420777555444');

    $result = namePersonCall($scene, [...$input, ...dvorakovaInput()]);

    expect($result['text'])->toContain($expected)
        ->and(People::load($scene->company, $id)['person']->short_name)->toBeNull();
})->with([
    'jméno' => [['name' => 'Svoboda'], 'Nikoho takového'],
    'neplatné ID: chyba jmenuje čtecí nástroj' => [['name' => 'Jana Horáková', 'person_id' => 'neni-to-uuid'], SearchRecordsTool::NAME],
    'neplatné ID a jméno jako telefon' => [['name' => '+420777555444', 'person_id' => 'neni-to-uuid'], SearchRecordsTool::NAME],
]);

it('tvary mimo tvar jsou chyba pro model, ne pád tahu', function (array $input) {
    $scene = Appointments::scene();
    $id = People::create($scene->company, 'Jana Horáková', '+420777555444');

    $result = namePersonCall($scene, ['name' => 'Jana Horáková', ...dvorakovaInput(), ...$input]);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain('Neuloženo')
        ->and(People::load($scene->company, $id)['person']->short_name)->toBeNull();
})->with([
    'řídicí znak v pádu' => [['dative' => "Dvořák\nové"]],
    'iniciála přes sloupec' => [['initial' => 'S'.str_repeat("\u{030C}", 17)]],
    'řídicí znak v novém jménu' => [['display_name' => "Jana\n Dvořáková"]],
]);

it('člověk bez jména a bez nového jména je chyba pro model', function () {
    $scene = Appointments::scene();
    $id = People::create($scene->company, null, '+420777555444');

    $result = namePersonCall($scene, ['name' => '+420777555444', ...dvorakovaInput()]);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain('nemá jméno')
        ->and(People::load($scene->company, $id)['person']->short_name)->toBeNull();
});

it('člověk jiné firmy podle person_id neexistuje a nic se u něj nezmění', function () {
    $scene = Appointments::scene();
    $other = Companies::create('Cizí firma');
    $foreign = People::create($other, 'Jana Horáková', '+420777555444');
    BlindFake::knows($foreign, 'schválně poslané cizí id: test hlídá, že ho firma tahu nenajde');

    $result = namePersonCall($scene, ['name' => 'Jana Horáková', 'person_id' => $foreign, ...dvorakovaInput()]);

    expect($result['text'])->toContain(SearchRecordsTool::NAME)
        ->and(People::load($other, $foreign)['person']->short_name)->toBeNull();
});

it('zákazníka bez jména i kontaktu pojmenuje podle adresy people/… ze šuplíku (živé zkoušení 4. 12. 2026)', function () {
    $scene = Appointments::scene();
    $created = People::run($scene->company, new CreatePerson(null, roles: [PersonRole::Customer]));
    $id = $created->data['person_id'];
    BlindFake::knows($id, 'adresa zákazníka zakázky z get_record, který test vynechává');

    $result = namePersonCall($scene, ['person_id' => "people/{$id}", 'display_name' => 'Veselý', 'short_name' => 'Veselý', 'initial' => 'V',
        'genitive' => 'Veselého', 'dative' => 'Veselému', 'accusative' => 'Veselého', 'instrumental' => 'Veselým']);
    $person = People::load($scene->company, $id)['person'];

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toStartWith('Uloženo: člověk bez jména → Veselý (krátce Veselý).')
        ->and($person->display_name)->toBe('Veselý')
        ->and($person->name_forms['dative'])->toBe('Veselému');
});

it('volání bez person_id i bez jména nic nezmění a model dostane, koho poslat', function (array $input) {
    $scene = Appointments::scene();

    $result = namePersonCall($scene, ['display_name' => 'Jana Dvořáková', ...$input, ...dvorakovaInput()]);

    expect($result['text'])->toStartWith(NamePersonTool::NO_TARGET)
        ->and($result['error'])->toBeTrue();
})->with([
    'nic' => [[]],
    'prázdné' => [['name' => ' ', 'person_id' => '']],
]);
