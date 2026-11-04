<?php

use App\Domain\Company\Company;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\Scopes\ScopeTypes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\CheckConstraints;
use Tests\Support\Firmy;
use Tests\Support\Rules;

/*
 * Databázové pojistky dohod (datový model §6, §10 bod 6): EXCLUDE jen pro vynucené druhy,
 * neměnné verze a CHECKy se zmrazeným seznamem v souladu s kódem. Řádek 2 tabulky testů #259.
 */

/** Platné ukončení otevřené verze: samo o sobě projde, s jinou změnou ne. */
const CLOSE = "valid_during = tstzrange(lower(valid_during), lower(valid_during) + interval '1 hour')";

/** Dohoda (identita) zapsaná mimo akci dohod, pro surové verze. */
function ruleRow(Company $company): string
{
    $id = (string) Str::uuid7();
    Rules::run($company, new VlozRadek('rules', ['id' => $id, 'company_id' => $company->id, 'state' => 'active', 'version' => 1]));

    return $id;
}

// Řádek 2.
it('dvě vynucené dohody téhož druhu na stejné úrovni a rozsahu s překryvem platnosti: uložení odmítne databáze (EXCLUDE)', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Rules::run($a, new VlozRadek('rule_versions', Rules::row($a, ruleRow($a), 'never_initiate', 'Sama nepiš.', '[2026-11-01 00:00+00,2026-11-10 00:00+00)')));

    expect(fn () => Rules::run($a, new VlozRadek('rule_versions', Rules::row($a, ruleRow($a), 'never_initiate', 'Klidně piš.', '[2026-11-05 00:00+00,)'))))
        ->toThrow(QueryException::class, 'rule_versions_enforced_overlap');
});

it('EXCLUDE pustí navazující platnost, jiný rozsah i překryv volného druhu', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $insert = fn (string $kind, string $range, string $scopeType = 'company', ?string $scopeId = null) => Rules::run($a, new VlozRadek('rule_versions', Rules::row($a, ruleRow($a), $kind, 'Věta.', $range, $scopeType, $scopeId)));

    $insert('never_initiate', '[2026-11-01 00:00+00,2026-11-10 00:00+00)');
    $insert('never_initiate', '[2026-11-10 00:00+00,)');
    $insert('never_initiate', '[2026-11-01 00:00+00,)', 'role', 'customer');
    $insert('tone', '[2026-11-01 00:00+00,)');
    $insert('tone', '[2026-11-02 00:00+00,)');

    expect(Rules::count($a))->toBe(5);
});

it('EXCLUDE drží přesně vynucené druhy z registru', function () {
    $excluded = CheckConstraints::values('rule_versions_enforced_overlap');

    foreach (app(RuleKinds::class)->all() as $kind) {
        expect(in_array($kind->name(), $excluded, true))->toBe($kind->enforced(), "Druh {$kind->name()}");
    }
    // TODO(#260): po registraci zbylých tří vynucených druhů porovnat celý seznam s registrem.
    expect($excluded)->toEqualCanonicalizing(['never_initiate', 'autonomy', 'initiation_window', 'briefing_time']);
});

it('verze je neměnná, změnit jde jen otevřenou platnost na ukončenou', function (string $set) {
    $a = Firmy::vytvor('Hájek podlahy');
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
    $a = Firmy::vytvor('Hájek podlahy');
    $row = Rules::row($a, ruleRow($a), 'tone', 'Věta.', '[2026-11-01 00:00+00,2026-11-02 00:00+00)');
    Rules::run($a, new VlozRadek('rule_versions', $row));

    expect(fn () => Rules::run($a, new RunStatement('update rule_versions set valid_during = ?::tstzrange where id = ?', [$range, $row['id']])))
        ->toThrow(QueryException::class, 'rule_versions_immutable');
})->with(['[2026-11-01 00:00+00,)', '[2026-11-01 00:00+00,2026-11-03 00:00+00)']);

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
