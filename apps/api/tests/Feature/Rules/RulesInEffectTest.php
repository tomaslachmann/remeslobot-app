<?php

use App\Domain\People\Groups\PersonGroup;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rules\Kinds\Tone\ToneKind;
use App\Domain\Rules\RuleSource;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleTarget;
use Carbon\CarbonImmutable;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Která dohoda platí (#259, ADR 0044): konkrétnější rozsah vyhrává (zakázka > člověk > skupina >
 * role > firma), bez dohody platí výchozí věta druhu. Řádky 1, 4 a 5 tabulky testů #259.
 */

// Řádek 1. Že brána a CustomerOutbox podle platné dohody zprávu pustí nebo odmítnou
// (`agreement_forbids`), testuje vynucení v #260; tady platná dohoda, podle které rozhodnou.
it('dohoda firmy never_initiate a dohoda člověka „Novákovi piš“: zpráva Novákovi projde (konkrétnější vyhrává)', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    $svoboda = People::create($a, 'Petr Svoboda', '602111222');
    // Konkrétnější dohoda je starší: vyhrává rozsahem, ne novější verzí.
    $this->travelTo('2026-11-04 08:00');
    $person = Rules::id(Rules::agree($a, 'never_initiate', 'person', $novak, 'Novákovi piš.', ['forbids' => false]));
    $this->travelTo('2026-11-04 09:00');
    $company = Rules::id(Rules::agree($a, 'never_initiate', 'company', null, 'Zákazníkům sama nikdy nepiš.', ['forbids' => true]));

    expect(Rules::inEffect($a, 'never_initiate', Rules::customer($novak)))
        ->versionId->toBe($person)
        ->params->toBe(['forbids' => false])
        ->source->toBe(RuleSource::Agreement)
        ->and(Rules::inEffect($a, 'never_initiate', Rules::customer($svoboda)))
        ->versionId->toBe($company)
        ->params->toBe(['forbids' => true]);
});

// Řádek 4.
it('dohoda firmy „tykám zákazníkům“ a dohoda člověka „Novákovi vykám“: Novák dostane vykání, ostatní tykání', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    $svoboda = People::create($a, 'Petr Svoboda', '602111222');
    $this->travelTo('2026-11-04 08:00');
    Rules::agree($a, 'tone', 'person', $novak, 'Novákovi vykám.');
    $this->travelTo('2026-11-04 09:00');
    Rules::agree($a, 'tone', 'company', null, 'Zákazníkům tykám.');

    expect(Rules::inEffect($a, 'tone', Rules::customer($novak)))->sentence->toBe('Novákovi vykám.')->scopeType->toBe('person')
        ->and(Rules::inEffect($a, 'tone', Rules::customer($svoboda)))->sentence->toBe('Zákazníkům tykám.')->scopeType->toBe('company');
});

// Řádek 5.
it('bez dohody o tónu platí výchozí vykání se zdrojem „výchozí, bez dohody“', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');

    expect(Rules::inEffect($a, 'tone', Rules::customer($novak)))
        ->sentence->toBe(ToneKind::FALLBACK)
        ->source->toBe(RuleSource::Default)
        ->versionId->toBeNull()
        ->scopeType->toBeNull();
});

it('druh bez výchozí věty a bez dohody neplatí vůbec', function () {
    $a = Companies::create('Hájek podlahy');

    expect(Rules::inEffect($a, 'never_initiate', new RuleTarget))->toBeNull();
});

it('pořadí rozsahů: zakázka > člověk > skupina > role > firma', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    $job = Jobs::create($a, $novak);
    // Od nejkonkrétnější: novější verze méně konkrétního rozsahu nevyhraje.
    // Věta je u všech stejná (skládá ji druh z parametrů, #260 b3), rozsah se pozná podle verze.
    $ids = [];
    foreach ([['job', $job], ['person', $novak], ['group', 'regular'], ['role', 'customer'], ['company', null]] as $i => [$type, $id]) {
        $this->travelTo(CarbonImmutable::parse('2026-11-04 08:00')->addMinutes($i));
        $ids[$type] = Rules::id(Rules::agree($a, 'never_initiate', $type, $id, "Dohoda pro {$type}.", ['forbids' => true]));
    }
    $winner = fn (RuleTarget $target) => array_search(Rules::inEffect($a, 'never_initiate', $target)?->versionId, $ids, true);

    expect($winner(new RuleTarget($novak, $job, [PersonRole::Customer], [PersonGroup::Regular])))->toBe('job')
        ->and($winner(new RuleTarget($novak, null, [PersonRole::Customer], [PersonGroup::Regular])))->toBe('person')
        ->and($winner(new RuleTarget(null, null, [PersonRole::Customer], [PersonGroup::Regular])))->toBe('group')
        ->and($winner(new RuleTarget(null, null, [PersonRole::Customer], [PersonGroup::New])))->toBe('role')
        ->and($winner(new RuleTarget(null, null, [PersonRole::Shop])))->toBe('company')
        ->and($winner(new RuleTarget(strtoupper($novak))))->toBe('person');
});

it('na stejné úrovni volného druhu platí novější verze', function () {
    $a = Companies::create('Hájek podlahy');
    $this->travelTo('2026-11-04 08:00');
    Rules::agree($a, 'tone', 'company', null, 'Zákazníkům tykám.');
    $this->travelTo('2026-11-04 09:00');
    Rules::agree($a, 'tone', 'company', null, 'Zákazníkům vykám.');

    expect(Rules::inEffect($a, 'tone', new RuleTarget))->sentence->toBe('Zákazníkům vykám.');
});

it('dohoda platí jen v době své platnosti', function () {
    $a = Companies::create('Hájek podlahy');
    $this->travelTo('2026-11-04 08:00');
    $old = Rules::id(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům tykám.'));
    $this->travelTo('2026-11-04 09:00');
    Rules::agree($a, 'tone', 'company', null, 'Zákazníkům vykám.', supersedes: $old);

    expect(Rules::inEffect($a, 'tone', new RuleTarget, now()->subMinutes(30)))->sentence->toBe('Zákazníkům tykám.')
        ->and(Rules::inEffect($a, 'tone', new RuleTarget, now()->subHours(2)))->source->toBe(RuleSource::Default)
        ->and(Rules::inEffect($a, 'tone', new RuleTarget))->sentence->toBe('Zákazníkům vykám.');
});

it('verze dohody, která není aktivní, neplatí', function (RuleState $state) {
    $a = Companies::create('Hájek podlahy');
    Rules::run($a, new InsertRow('rule_versions', Rules::row($a, Rules::identity($a, $state), 'tone', 'Zákazníkům tykám.', '[2026-11-01 00:00:00+00,)')));

    expect(Rules::inEffect($a, 'tone', new RuleTarget))->source->toBe(RuleSource::Default);
})->with([RuleState::Ended, RuleState::DisabledAuto]);
