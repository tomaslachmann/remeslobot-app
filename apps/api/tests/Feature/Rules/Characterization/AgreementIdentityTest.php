<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\Rules;

/*
 * Charakterizace dnešního chování (#2536, epik #2533): identita vynucené dohody na rozsahu je druh a `params.topic`,
 * nic jiného. Že se různé oblasti (`topic`) nepřekrývají a stejná ano, drží `RulesSchemaTest` a `AgreeRuleTest` (#260).
 *
 * ADR 0051 (Identita dohody) to nemění: druh, který má na rozsahu víc dohod vedle sebe, ukládá svou identitu do `topic`
 * (`activity` jméno činnosti, scénář 49), funkce `rule_version_topic()` ani `EXCLUDE` se podle druhu nevětví. Tyhle testy
 * jsou důvod pro ten tvar a mají po etapě 3 zůstat zelené.
 *
 * | Situace | Dnes | Cíl (ADR 0051) | Etapa |
 * |---|---|---|---|
 * | dvě dohody téhož druhu a rozsahu, které se liší jen jiným klíčem než `topic` (třeba `activity`) | kolidují (`EXCLUDE`) | stejně (DRŽÍ); proto `activity` ukládá jméno činnosti do `topic` | 3 (#2538) |
 */

// DRŽÍ i po etapě 3 (#2538): funkce se nemění, jméno činnosti patří do `topic`.
it('téma dohody pro EXCLUDE je jen `params.topic`: jiný klíč (činnost, `area`) dohody nerozliší', function (array $params, string $topic) {
    $row = DB::selectOne('select rule_version_topic(?::jsonb) as topic', [json_encode((object) $params)]);

    expect($row->topic)->toBe($topic);
})->with([
    'bez parametrů' => [[], ''],
    'oblast uložená jako topic' => [['level' => 'ask', 'topic' => 'money'], 'money'],
    'oblast pod jménem area (tak ji posílá věta, neukládá se)' => [['level' => 'ask', 'area' => 'money'], ''],
    'činnost: balík pro účetní' => [['activity' => 'accountant_pack', 'enabled' => true], ''],
    'činnost: týdenní shrnutí' => [['activity' => 'weekly_summary', 'enabled' => true], ''],
])->group('agreements-kept');

// DRŽÍ i po etapě 3 (#2538): identita mimo `topic` dohody nerozliší; s činností v `topic` platí vedle sebe (`RulesSchemaTest`).
it('dvě vynucené dohody téhož druhu a rozsahu, které se liší jen činností, se překrývat nesmí (EXCLUDE)', function () {
    $a = Companies::create('Hájek podlahy');
    $insert = fn (string $activity) => Rules::run($a, new InsertRow('rule_versions', [...Rules::row($a, Rules::identity($a), 'autonomy', 'Věta.', '[2026-11-01 00:00+00,)'), 'params' => json_encode(['activity' => $activity, 'enabled' => true])]));

    $insert('accountant_pack');

    expect(fn () => $insert('weekly_summary'))->toThrow(QueryException::class, 'rule_versions_enforced_overlap')
        ->and(Rules::count($a))->toBe(1);
})->group('agreements-kept');
