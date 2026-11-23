<?php

use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\Scopes\ScopeTypes;
use Illuminate\Database\QueryException;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CheckConstraints;
use Tests\Support\Companies;
use Tests\Support\Rules;

/*
 * Databázové pojistky dohod (datový model §6, §10 bod 6): EXCLUDE jen pro vynucené druhy,
 * neměnné verze a CHECKy se zmrazeným seznamem v souladu s kódem. Řádek 2 tabulky testů #259.
 */

/** Platné ukončení otevřené verze: samo o sobě projde, s jinou změnou ne. */
const CLOSE = "valid_during = tstzrange(lower(valid_during), lower(valid_during) + interval '1 hour')";

// Řádek 2.
it('dvě vynucené dohody téhož druhu na stejné úrovni a rozsahu s překryvem platnosti: uložení odmítne databáze (EXCLUDE)', function () {
    $a = Companies::create('Hájek podlahy');
    Rules::run($a, new InsertRow('rule_versions', Rules::row($a, Rules::identity($a), 'never_initiate', 'Sama nepiš.', '[2026-11-01 00:00+00,2026-11-10 00:00+00)')));

    expect(fn () => Rules::run($a, new InsertRow('rule_versions', Rules::row($a, Rules::identity($a), 'never_initiate', 'Klidně piš.', '[2026-11-05 00:00+00,)'))))
        ->toThrow(QueryException::class, 'rule_versions_enforced_overlap');
});

it('EXCLUDE pustí navazující platnost, jiný rozsah i překryv volného druhu', function () {
    $a = Companies::create('Hájek podlahy');
    $insert = fn (string $kind, string $range, string $scopeType = 'company', ?string $scopeId = null) => Rules::run($a, new InsertRow('rule_versions', Rules::row($a, Rules::identity($a), $kind, 'Věta.', $range, $scopeType, $scopeId)));

    $insert('never_initiate', '[2026-11-01 00:00+00,2026-11-10 00:00+00)');
    $insert('never_initiate', '[2026-11-10 00:00+00,)');
    $insert('never_initiate', '[2026-11-01 00:00+00,)', 'role', 'customer');
    $insert('tone', '[2026-11-01 00:00+00,)');
    $insert('tone', '[2026-11-02 00:00+00,)');

    expect(Rules::count($a))->toBe(5);
});

it('EXCLUDE dělí vynucené dohody podle oblasti: různé oblasti se překrývat smí, stejná ne (#260)', function () {
    $a = Companies::create('Hájek podlahy');
    $insert = fn (?string $area) => Rules::run($a, new InsertRow('rule_versions', [...Rules::row($a, Rules::identity($a), 'never_initiate', 'Věta.', '[2026-11-01 00:00+00,)'), 'params' => json_encode(['forbids' => true, ...($area === null ? [] : ['topic' => $area])])]));

    $insert('money');
    $insert('appointments');
    $insert(null);

    expect(fn () => $insert('money'))->toThrow(QueryException::class, 'rule_versions_enforced_overlap')
        ->and(fn () => $insert(null))->toThrow(QueryException::class, 'rule_versions_enforced_overlap');
});

it('EXCLUDE drží přesně vynucené druhy z registru', function () {
    $excluded = CheckConstraints::values('rule_versions_enforced_overlap');

    foreach (app(RuleKinds::class)->all() as $kind) {
        expect(in_array($kind->name(), $excluded, true))->toBe($kind->enforced(), "Druh {$kind->name()}");
    }
    // TODO(#260): po registraci `autonomy` (část c, po #58) porovnat celý seznam s registrem.
    expect($excluded)->toEqualCanonicalizing(['never_initiate', 'autonomy', 'initiation_window', 'briefing_time']);
});

it('verze je neměnná, změnit jde jen otevřenou platnost na ukončenou', function (string $set) {
    $a = Companies::create('Hájek podlahy');
    $this->travelTo('2026-11-04 08:00');
    $id = Rules::id(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům tykám.'));

    expect(fn () => Rules::run($a, new RunStatement("update rule_versions set {$set} where id = ?", [$id])))
        ->toThrow(QueryException::class, 'rule_versions_immutable');
})->with([
    'věta' => "canonical_sentence = 'Zákazníkům vykám.'",
    'věta s ukončením' => "canonical_sentence = 'Zákazníkům vykám.', ".CLOSE,
    'rozsah s ukončením' => "scope_type = 'role', scope_id = 'customer', ".CLOSE,
    'parametry s ukončením' => "params = '{\"x\": 1}', ".CLOSE,
    'začátek platnosti' => "valid_during = tstzrange(lower(valid_during) - interval '1 day', null)",
    'ukončení se změnou začátku' => "valid_during = tstzrange(lower(valid_during) + interval '1 minute', lower(valid_during) + interval '1 hour')",
]);

it('ukončenou platnost už nejde změnit ani znovu otevřít', function (string $range) {
    $a = Companies::create('Hájek podlahy');
    $row = Rules::row($a, Rules::identity($a), 'tone', 'Věta.', '[2026-11-01 00:00+00,2026-11-02 00:00+00)');
    Rules::run($a, new InsertRow('rule_versions', $row));

    expect(fn () => Rules::run($a, new RunStatement('update rule_versions set valid_during = ?::tstzrange where id = ?', [$range, $row['id']])))
        ->toThrow(QueryException::class, 'rule_versions_immutable');
})->with(['[2026-11-01 00:00+00,)', '[2026-11-01 00:00+00,2026-11-03 00:00+00)']);

it('platnost verze má konečný začátek; konec chybí, dokud verze platí, jinak je konečný', function () {
    $a = Companies::create('Hájek podlahy');
    $open = Rules::row($a, Rules::identity($a), 'tone', 'Věta.', '[2026-11-01 00:00+00,)');
    Rules::run($a, new InsertRow('rule_versions', $open));
    Rules::run($a, new InsertRow('rule_versions', Rules::row($a, Rules::identity($a), 'tone', 'Věta.', '[2026-11-01 00:00+00,2026-11-02 00:00+00)')));
    Rules::run($a, new RunStatement('update rule_versions set '.CLOSE.' where id = ?', [$open['id']]));

    expect(Rules::count($a))->toBe(2)
        ->and(Rules::version($a, $open['id'])->valid_until)->not->toBeNull();
});

it('databáze odmítne platnost verze s nekonečnou nebo chybějící mezí', function (string $range) {
    $a = Companies::create('Hájek podlahy');

    expect(fn () => Rules::run($a, new InsertRow('rule_versions', Rules::row($a, Rules::identity($a), 'tone', 'Věta.', $range))))
        ->toThrow(QueryException::class, 'rule_versions_valid_during_check');
})->with([
    'od minus nekonečna' => '[-infinity,2026-11-02 00:00+00)',
    'od minus nekonečna bez konce' => '[-infinity,)',
    'do nekonečna' => '[2026-11-01 00:00+00,infinity)',
    'bez začátku' => '(,2026-11-02 00:00+00)',
    'prázdná' => 'empty',
]);

// Ukončení na `infinity` by trigger neměnnosti pustil a verze by platila navždy bez možnosti nahrazení.
it('platnost verze nejde ukončit na nekonečno', function () {
    $a = Companies::create('Hájek podlahy');
    $row = Rules::row($a, Rules::identity($a), 'tone', 'Věta.', '[2026-11-01 00:00+00,)');
    Rules::run($a, new InsertRow('rule_versions', $row));

    expect(fn () => Rules::run($a, new RunStatement("update rule_versions set valid_during = tstzrange(lower(valid_during), 'infinity') where id = ?", [$row['id']])))
        ->toThrow(QueryException::class, 'rule_versions_valid_during_check');
});

it('hodnoty v kódu a CHECK v databázi se shodují', function (string $constraint, array $values) {
    expect(CheckConstraints::values($constraint))->toEqualCanonicalizing($values);
})->with([
    'stav dohody' => fn () => ['rules_state_check', array_column(RuleState::cases(), 'value')],
    'původ verze' => fn () => ['rule_versions_origin_check', array_column(RuleOrigin::cases(), 'value')],
]);

it('typy rozsahu mají různou konkrétnost v pořadí zakázka > člověk > skupina > role > firma', function () {
    $order = array_map(fn ($scope) => $scope->name(), app(ScopeTypes::class)->all());
    usort($order, fn (string $x, string $y) => app(ScopeTypes::class)->get($y)->specificity() <=> app(ScopeTypes::class)->get($x)->specificity());

    expect($order)->toBe(['job', 'person', 'group', 'role', 'company'])
        ->and(array_unique(array_map(fn ($scope) => $scope->specificity(), app(ScopeTypes::class)->all())))->toHaveCount(5);
});
