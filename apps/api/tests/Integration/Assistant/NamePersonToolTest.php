<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\NamePerson\NamePersonTool;
use App\Domain\People\Roles\PersonRole;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\People;

/*
 * Nástroj `name_person` (#458): řemeslník větou člověka pojmenuje, přejmenuje, nebo opraví tvar.
 * Model pošle jméno i tvary ve volání a kód je uloží; koho myslí, najde jako `visits`.
 */

uses(CistaDatabaze::class);

beforeEach(fn () => TradesmanTurns::install());

function dvorakovaInput(array $override = []): array
{
    return ['short_name' => 'Dvořáková', 'initial' => 'D', 'genitive' => 'Dvořákové', 'dative' => 'Dvořákové', 'accusative' => 'Dvořákovou', 'instrumental' => 'Dvořákovou', ...$override];
}

/** Tah, ve kterém model zavolá `name_person`; vrátí výsledek pro model. */
function namePersonCall(Appointments $scene, array $input): array
{
    $model = TradesmanTurns::ask($scene, 'Jana se přejmenovala.', [Reply::withToolCall(NamePersonTool::NAME, $input, id: 'call_name'), Reply::withText('Hotovo.')]);
    $result = $model->prompts()[1]->messages[2]->content[0];

    return ['text' => $result->content, 'error' => $result->isError];
}

it('přejmenuje člověka podle jména a uloží tvary od modelu', function () {
    $scene = Appointments::scene();
    $id = People::create($scene->company, 'Jana Horáková', '+420777555444');

    $result = namePersonCall($scene, ['name' => 'Horáková', 'display_name' => 'Jana Dvořáková', ...dvorakovaInput()]);
    $person = People::load($scene->company, $id)['person'];

    expect($result['error'])->toBeFalse()
        ->and($person->display_name)->toBe('Jana Dvořáková')
        ->and($person->short_name)->toBe('Dvořáková')
        ->and($person->initial)->toBe('D')
        ->and($person->name_forms['accusative'])->toBe('Dvořákovou');
});

it('oprava bez nového jména jméno nechá', function () {
    $scene = Appointments::scene();
    $id = People::create($scene->company, 'Josef Malý', '+420777555444');

    namePersonCall($scene, ['name' => 'Malý', ...dvorakovaInput(['short_name' => 'Pepa', 'initial' => 'P'])]);
    $person = People::load($scene->company, $id)['person'];

    expect([$person->display_name, $person->short_name])->toBe(['Josef Malý', 'Pepa']);
});

it('člověka bez jména najde podle čísla přesnou shodou', function () {
    $scene = Appointments::scene();
    $id = People::create($scene->company, null, '+420777555444');

    namePersonCall($scene, ['name' => '777 555 444', 'display_name' => 'Jana Dvořáková', ...dvorakovaInput()]);

    expect(People::load($scene->company, $id)['person']->display_name)->toBe('Jana Dvořáková');
});

it('víc lidí se stejným jménem vrátí na výběr a nic nezmění; pak platí person_id', function () {
    $scene = Appointments::scene();
    $jana = People::create($scene->company, 'Jana Nováková', '+420777555444');
    $marie = People::create($scene->company, 'Marie Nováková', '+420602111222', [PersonRole::Customer]);

    $result = namePersonCall($scene, ['name' => 'Nováková', 'display_name' => 'Jana Dvořáková', ...dvorakovaInput()]);
    $body = json_decode(explode("\n\n", $result['text'])[0], true);

    expect(array_column($body['body']['candidates'], 'person_id'))->toEqualCanonicalizing([$jana, $marie])
        ->and(People::load($scene->company, $jana)['person']->short_name)->toBeNull();

    namePersonCall($scene, ['name' => 'Nováková', 'person_id' => $marie, 'display_name' => 'Marie Dvořáková', ...dvorakovaInput()]);

    expect(People::load($scene->company, $marie)['person']->display_name)->toBe('Marie Dvořáková')
        ->and(People::load($scene->company, $jana)['person']->display_name)->toBe('Jana Nováková');
});

it('neznámé jméno ani cizí ID nikoho nezmění', function (array $input) {
    $scene = Appointments::scene();
    $id = People::create($scene->company, 'Jana Horáková', '+420777555444');

    $result = namePersonCall($scene, [...$input, ...dvorakovaInput()]);

    expect($result['text'])->toContain('Nikoho takového')
        ->and(People::load($scene->company, $id)['person']->short_name)->toBeNull();
})->with([
    'jméno' => [['name' => 'Svoboda']],
    'neplatné ID' => [['name' => 'Horáková', 'person_id' => 'neni-to-uuid']],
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
    $other = Firmy::vytvor('Cizí firma');
    $foreign = People::create($other, 'Jana Horáková', '+420777555444');

    $result = namePersonCall($scene, ['name' => 'Horáková', 'person_id' => $foreign, ...dvorakovaInput()]);

    expect($result['text'])->toContain('Nikoho takového')
        ->and(People::load($other, $foreign)['person']->short_name)->toBeNull();
});
