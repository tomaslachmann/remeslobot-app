<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposePersonMerge\ProposePersonMergeTool;
use App\Domain\Assistant\Tools\RecordPerson\Operations\Record\RecordOperation;
use App\Domain\Assistant\Tools\RecordPerson\RecordPersonTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Person;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;
use Tests\Support\People;

/*
 * Nástroj `record_person` (#1563): řemeslník větou zapíše nového člověka s kontaktem, druhem, rolí a tvary jména,
 * nebo existujícímu přidá či potvrdí kontakt. Tabulka chování z ticketu:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „zapiš si Jana Nováka, 777 123 456“ | nový člověk s telefonem a tvary jména, krok `person_recorded` |
 * | „Hornbach Černý Most, prodejna, 225 …“ | firma s rolí prodejna |
 * | číslo má jiný člověk | nic se nezaloží, výsledek jmenuje vlastníka a sloučení |
 * | „jo, zapiš mu ten e-mail, co psal“ | neověřený e-mail se stane identifikátorem, krok `person_contact_added` |
 * | neplatné číslo | odmítnuto, Bára se zeptá |
 * | dva Novákové a „přidej Novákovi e-mail“ | nic se nezmění, kandidáti na výběr |
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

afterEach(fn () => Turns::repairInserts());

function recordPersonNovakForms(): array
{
    return ['short_name' => 'Novák', 'initial' => 'N', 'genitive' => 'Nováka', 'dative' => 'Novákovi', 'accusative' => 'Nováka', 'instrumental' => 'Novákem'];
}

/** Tah, ve kterém model zavolá `record_person`; vrátí výsledek pro model. */
function recordPersonCall(Appointments $scene, array $input, string $said = 'Zapiš si Jana Nováka, 606 111 222.'): array
{
    $model = TradesmanTurns::ask($scene, $said, [Reply::withToolCall(RecordPersonTool::NAME, ['operation' => RecordOperation::NAME, ...$input], id: 'call_person'), Reply::withText('Hotovo.')]);
    $result = ReplyTurns::toolResult($model, 'call_person');

    return ['text' => $result->content, 'error' => $result->isError];
}

/** Lidé firmy podle jména (bez zákazníka scény, který jméno nemá). */
function recordPersonNamed(Appointments $scene, string $name): ?Person
{
    return CompanyContext::run($scene->company->id, fn () => Person::query()->where('display_name', $name)->first());
}

/** Změny kroků „udělal“ v deníku firmy. */
function recordPersonSteps(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => AssistantStep::query()->whereNotNull('result->change')->pluck('result')->map(fn (array $result) => $result['change'])->all());
}

it('zapíše nového člověka s telefonem, rolí a tvary jména a krok person_recorded', function () {
    $scene = Appointments::scene();

    $result = recordPersonCall($scene, ['name' => 'Jan Novák', 'phone' => '606 111 222', 'role' => 'customer', ...recordPersonNovakForms(), 'gender' => 'male']);
    $person = recordPersonNamed($scene, 'Jan Novák');
    $loaded = People::load($scene->company, $person->id);

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toStartWith("Zapsáno: nový člověk Jan Novák (+420 606 111 222) (person_id {$person->id}).")
        ->and($loaded['identifiers'])->toBe(['phone:+420606111222'])
        ->and($loaded['roles'])->toBe(['customer'])
        ->and([$person->kind->value, $person->short_name, $person->initial, $person->name_forms['dative'], $person->gender?->value])->toBe(['individual', 'Novák', 'N', 'Novákovi', 'male'])
        ->and(recordPersonSteps($scene))->toBe(['person_recorded']);
});

it('zapíše firmu s rolí prodejna', function () {
    $scene = Appointments::scene();

    recordPersonCall($scene, ['name' => 'Hornbach Černý Most', 'kind' => 'organization', 'role' => 'shop', 'phone' => '225 111 333', 'short_name' => 'Hornbach', 'initial' => 'H', 'genitive' => 'Hornbachu', 'dative' => 'Hornbachu', 'accusative' => 'Hornbach', 'instrumental' => 'Hornbachem'], 'Hornbach Černý Most, prodejna, 225 111 333.');
    $person = recordPersonNamed($scene, 'Hornbach Černý Most');

    expect($person->kind->value)->toBe('organization')
        ->and(People::load($scene->company, $person->id)['roles'])->toBe(['shop']);
});

it('číslo, které má jiný člověk, nic nezaloží a výsledek jmenuje vlastníka', function () {
    $scene = Appointments::scene();
    $owner = People::create($scene->company, 'Karel Dvořák', '+420606111222');
    $before = People::count($scene->company);

    $result = recordPersonCall($scene, ['name' => 'Jan Novák', 'phone' => '606 111 222', ...recordPersonNovakForms()]);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toBe(sprintf(RecordOperation::TAKEN_BY_NEW, "Karel Dvořák (+420 606 111 222) (person_id {$owner})"))
        ->and(People::count($scene->company))->toBe($before)
        ->and(recordPersonSteps($scene))->toBe([]);
});

it('kontakt jiného člověka existujícímu nic nepřidá a výsledek nabídne sloučení', function () {
    $scene = Appointments::scene();
    $owner = People::create($scene->company, 'Karel Dvořák', '+420606111222');
    $jan = People::create($scene->company, 'Jan Novák', '+420602333444');
    BlindFake::knows($jan, 'ID z hledání, které tah nespouští');

    $result = recordPersonCall($scene, ['person_id' => $jan, 'phone' => '606 111 222'], 'Novák má i číslo 606 111 222.');

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain("Karel Dvořák (+420 606 111 222) (person_id {$owner})")
        ->and($result['text'])->toContain(ProposePersonMergeTool::NAME)
        ->and(People::load($scene->company, $jan)['identifiers'])->toBe(['phone:+420602333444']);
});

it('potvrzený neověřený e-mail je identifikátor a z neověřených zmizí', function () {
    $scene = Appointments::scene();
    People::run($scene->company, new RecordUnverifiedContact($scene->customerId, 'Petr Malý', ['email' => 'petr@maly.cz', 'phone' => '+420603000111']));
    BlindFake::knows($scene->customerId, 'ID z get_person_contact, které tah nespouští');

    $result = recordPersonCall($scene, ['person_id' => $scene->customerId, 'email' => 'petr@maly.cz'], 'Jo, zapiš mu ten e-mail, co psal.');
    $loaded = People::load($scene->company, $scene->customerId);

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toStartWith('Zapsáno: Petr Malý (+420 777 123 456, petr@maly.cz)')
        ->and($loaded['identifiers'])->toBe(['email:petr@maly.cz', 'phone:+420777123456'])
        ->and($loaded['person']->unverified_contacts)->toBe(['phone' => '+420603000111'])
        ->and(recordPersonSteps($scene))->toBe(['person_contact_added']);
});

it('kontakt, který člověk už má, nic nezmění a krok v deníku nepřidá', function () {
    $scene = Appointments::scene();
    $jan = People::create($scene->company, 'Jan Novák', '+420602333444');
    BlindFake::knows($jan, 'ID z hledání, které tah nespouští');

    $result = recordPersonCall($scene, ['person_id' => $jan, 'phone' => '602 333 444'], 'Novák má číslo 602 333 444.');

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toStartWith("Jan Novák (+420 602 333 444) (person_id {$jan}) ten kontakt už má, nic nového se nezapsalo.")
        ->and(People::load($scene->company, $jan)['identifiers'])->toBe(['phone:+420602333444'])
        ->and(recordPersonSteps($scene))->toBe([]);
});

it('tah, který spadl až po založení, obnovený druhým tahem téže věty: původní výsledek, bez jmenovce i druhého člověka', function () {
    $scene = Appointments::scene();
    $call = fn (): Reply => Reply::withToolCall(RecordPersonTool::NAME, ['operation' => RecordOperation::NAME, 'name' => 'Jan Novák', 'phone' => '606 111 222', ...recordPersonNovakForms()], id: 'call_person');
    FakeModel::swap([$call(), Reply::withText('Hotovo.')]);
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'Zapiš si Jana Nováka, 606 111 222.']);
    // Výsledek volání se nezapíše, takže obnova volání nástroje pustí znovu (ne jen přehraje z paměti).
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    expect(fn () => TradesmanTurns::run($scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    $person = recordPersonNamed($scene, 'Jan Novák');
    $before = People::count($scene->company);

    $model = FakeModel::swap([$call(), Reply::withText('Hotovo.')]);
    TradesmanTurns::run($scene);
    // Obnovený tah nese výsledek přehraného i zopakovaného volání se stejným id; hlídá se ten poslední.
    $result = array_last(ReplyTurns::toolResults($model));

    expect($result->toolCallId)->toBe('call_person')
        ->and($result->isError)->toBeFalse()
        ->and($result->content)->toStartWith("Zapsáno: nový člověk Jan Novák (+420 606 111 222) (person_id {$person->id}).")
        ->and(People::count($scene->company))->toBe($before)
        ->and(recordPersonSteps($scene))->toBe(['person_recorded']);
});

it('neplatné číslo odmítne a nic nezaloží', function () {
    $scene = Appointments::scene();
    $before = People::count($scene->company);

    $result = recordPersonCall($scene, ['name' => 'Jan Novák', 'phone' => '123', ...recordPersonNovakForms()]);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toStartWith('Nic se nezapsalo:')
        ->and($result['text'])->toContain('Zeptej se řemeslníka')
        ->and(People::count($scene->company))->toBe($before);
});

it('dva Novákové: jméno nic nezmění a vrátí oba na výběr, nový až s new_person', function () {
    $scene = Appointments::scene();
    $jan = People::create($scene->company, 'Jan Novák', '+420602333444');
    $petr = People::create($scene->company, 'Petr Novák', '+420602555666');
    $before = People::count($scene->company);

    $result = recordPersonCall($scene, ['name' => 'Novák', 'email' => 'novak@example.cz', ...recordPersonNovakForms()], 'Přidej Novákovi e-mail novak@example.cz.');
    $candidates = json_decode(explode("\n\n", $result['text'])[0], true)['body']['candidates'];

    expect(array_column($candidates, 'person_id'))->toEqualCanonicalizing([$jan, $petr])
        ->and($result['text'])->toEndWith(RecordOperation::NAMESAKES)
        ->and(People::count($scene->company))->toBe($before)
        ->and(People::load($scene->company, $jan)['identifiers'])->toBe(['phone:+420602333444']);

    recordPersonCall($scene, ['name' => 'Novák', 'email' => 'novak@example.cz', 'new_person' => true, ...recordPersonNovakForms()], 'Ne, to je jiný Novák, nový.');

    expect(People::count($scene->company))->toBe($before + 1);
});

it('neúplné tvary jména nového člověka nic nezaloží', function () {
    $scene = Appointments::scene();
    $before = People::count($scene->company);

    $result = recordPersonCall($scene, ['name' => 'Jan Novák', 'phone' => '606 111 222', 'short_name' => 'Novák']);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain('tvary nejsou úplné')
        ->and(People::count($scene->company))->toBe($before);
});

it('bez jména i kontaktu, nebo se dvěma kontakty pro existujícího, nic nezapíše', function (array $input, string $text) {
    $scene = Appointments::scene();
    BlindFake::knows($scene->customerId, 'ID z hledání, které tah nespouští');
    $input = array_map(fn (mixed $value) => $value === 'CUSTOMER' ? $scene->customerId : $value, $input);

    $result = recordPersonCall($scene, $input);

    expect($result)->toBe(['text' => $text, 'error' => true]);
})->with([
    'nic' => [['kind' => 'individual'], RecordOperation::NOTHING],
    'dva kontakty existujícímu' => [['person_id' => 'CUSTOMER', 'phone' => '606 111 222', 'email' => 'a@b.cz'], RecordOperation::ONE_CONTACT],
]);
