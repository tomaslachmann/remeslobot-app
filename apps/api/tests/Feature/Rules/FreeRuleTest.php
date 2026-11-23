<?php

use App\Domain\Actions\Outcome;
use App\Domain\People\Groups\PersonGroup;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Kinds\Tone\ToneKind;
use App\Domain\Rules\RuleTarget;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Volná dohoda `free` (#261, ADR 0044): věta řemeslníka mimo vynucené druhy. Uloží se s rozsahem
 * a kanonickou větou, kód ji nevynucuje a volných dohod platí víc najednou. Řádek 1 tabulky testů
 * #261 (uložení a žádné vynucení; že je ve složce, testuje `DossierContentsTest`, že myšlení
 * urguje až 5. den, eval).
 */

// Řádek 1.
it('„Nabídky urguj po pěti dnech“ se uloží jako volná dohoda s větou a nic nevynucuje', function () {
    $a = Companies::create('Hájek podlahy');

    $id = Rules::id(Rules::agree($a, 'free', 'company', null, '  Nabídky urguj po pěti dnech. '));

    expect(Rules::stored($a, $id))->toMatchArray([
        'kind' => 'free',
        'scope_type' => 'company',
        'scope_id' => $a->id,
        'canonical_sentence' => 'Nabídky urguj po pěti dnech.',
        'origin' => 'sentence',
        'params' => '{}',
    ])
        ->and(app(RuleKinds::class)->get('free')->enforced())->toBeFalse()
        ->and(Rules::allInEffect($a, 'free', new RuleTarget))->toBe([['company', 'Nabídky urguj po pěti dnech.', 'agreement']]);
});

it('volné dohody na stejné úrovni se nevylučují: druhá vznikne bez nabídky nahrazení a platí obě', function () {
    $a = Companies::create('Hájek podlahy');
    $this->travelTo('2026-11-04 08:00');
    Rules::id(Rules::agree($a, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));
    $this->travelTo('2026-11-04 09:00');

    $second = Rules::agree($a, 'free', 'company', null, 'Faktury připomínej tři dny po splatnosti.');

    expect($second->outcome)->toBe(Outcome::Ok)
        ->and(Rules::count($a, 'rules'))->toBe(2)
        ->and(Rules::allInEffect($a, 'free', new RuleTarget))->toBe([
            ['company', 'Faktury připomínej tři dny po splatnosti.', 'agreement'],
            ['company', 'Nabídky urguj po pěti dnech.', 'agreement'],
        ]);
});

it('volné dohody platí všechny, které cíl pokrývají, od nejkonkrétnější; cizí rozsah ne', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    $svoboda = People::create($a, 'Petr Svoboda', '602111222');
    $job = Jobs::create($a, $novak);
    $this->travelTo('2026-11-04 08:00');
    Rules::id(Rules::agree($a, 'free', 'job', $job, 'Na koupelně u Nováka se nespěchá.'));
    $this->travelTo('2026-11-04 09:00');
    Rules::id(Rules::agree($a, 'free', 'person', $novak, 'Novákovi volej jen odpoledne.'));
    $this->travelTo('2026-11-04 10:00');
    Rules::id(Rules::agree($a, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));

    expect(Rules::allInEffect($a, 'free', new RuleTarget($novak, $job)))->toBe([
        ['job', 'Na koupelně u Nováka se nespěchá.', 'agreement'],
        ['person', 'Novákovi volej jen odpoledne.', 'agreement'],
        ['company', 'Nabídky urguj po pěti dnech.', 'agreement'],
    ])
        ->and(Rules::allInEffect($a, 'free', Rules::customer($svoboda)))->toBe([['company', 'Nabídky urguj po pěti dnech.', 'agreement']])
        // Jedna dohoda druhu (`of`) je i u volných vět ta nejkonkrétnější.
        ->and(Rules::inEffect($a, 'free', Rules::customer($novak)))->sentence->toBe('Novákovi volej jen odpoledne.');
});

// Review #1262 L3: role a skupina jsou rozsahy volné dohody; role se ve složce opravdu počítá.
it('volná dohoda pro roli pokryje člověka s rolí a jiného ne; pro skupinu se uloží a pokryje člena', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    Rules::id(Rules::agree($a, 'free', 'role', 'customer', 'Zákazníkům volej jen odpoledne.'));
    $group = Rules::id(Rules::agree($a, 'free', 'group', 'regular', 'Stálým zákazníkům neurguj.'));

    expect(Rules::stored($a, $group))->toMatchArray(['scope_type' => 'group', 'scope_id' => 'regular'])
        ->and(Rules::allInEffect($a, 'free', Rules::customer($novak)))->toBe([['role', 'Zákazníkům volej jen odpoledne.', 'agreement']])
        ->and(Rules::allInEffect($a, 'free', new RuleTarget($novak, roles: [PersonRole::Shop])))->toBe([])
        ->and(Rules::allInEffect($a, 'free', new RuleTarget($novak, groups: [PersonGroup::Regular])))->toBe([['group', 'Stálým zákazníkům neurguj.', 'agreement']]);
});

it('bez volné dohody neplatí nic', function () {
    $a = Companies::create('Hájek podlahy');

    expect(Rules::allInEffect($a, 'free', new RuleTarget))->toBe([])
        ->and(Rules::inEffect($a, 'free', new RuleTarget))->toBeNull();
});

it('volná dohoda je jen věta: parametry odmítne', function () {
    $a = Companies::create('Hájek podlahy');

    $result = Rules::agree($a, 'free', 'company', null, 'Nabídky urguj po pěti dnech.', ['days' => 5]);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toMatchArray(['code' => 'invalid_rule_params'])
        ->and(Rules::count($a))->toBe(0);
});

it('tón a „nikdy nezahajuj“ dál platí jen nejkonkrétnější, bez dohody tón výchozí věta', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    $this->travelTo('2026-11-04 08:00');
    Rules::agree($a, 'tone', 'person', $novak, 'Novákovi vykám.');
    Rules::id(Rules::agree($a, 'never_initiate', 'person', $novak, 'Novákovi piš.', ['forbids' => false]));
    $this->travelTo('2026-11-04 09:00');
    Rules::agree($a, 'tone', 'company', null, 'Zákazníkům tykám.');
    Rules::id(Rules::agree($a, 'never_initiate', 'company', null, 'Zákazníkům sama nikdy nepiš.', ['forbids' => true]));

    expect(Rules::allInEffect($a, 'tone', Rules::customer($novak)))->toBe([['person', 'Novákovi vykám.', 'agreement']])
        ->and(Rules::allInEffect($a, 'never_initiate', Rules::customer($novak)))->toBe([['person', 'Sama zprávy zahajovat smíš.', 'agreement']])
        ->and(Rules::allInEffect(Companies::create('Svoboda stavby'), 'tone', new RuleTarget))->toBe([[null, ToneKind::FALLBACK, 'default']]);
});
