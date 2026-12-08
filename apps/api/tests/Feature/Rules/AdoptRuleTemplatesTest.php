<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Outcome;
use App\Domain\Rules\Actions\AdoptRuleTemplates;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Templates\RuleTemplate;
use App\Domain\Rules\Templates\RuleTemplates;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Rules;
use Tests\Support\TablePrivileges;

/*
 * Šablona dohod oboru (#262): obor podlahář má čtyři výchozí volné dohody z vize 4.1. Řemeslník je potvrdí jedním
 * „ano“ celé (zakladatel 21. 11. 2026) a stanou se z nich dohody firmy s původem `template`. Servis, sezóna a recenze
 * v šabloně nejsou.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | šablona oboru podlahář | přesně čtyři volné dohody pro celou firmu, v tomto pořadí; u zakázky a poptávky Bára upozorní řemeslníka |
 * | ID řádků šablony | pevná, odkazují na ně potvrzené dohody |
 * | šablony oboru vložené mimo pořadí | čtou se podle `position` |
 * | tabulka šablon | sdílená, bez RLS; aplikace ji smí jen číst |
 * | řemeslník potvrdí šablonu | čtyři dohody firmy s původem `template`, odkazem na šablonu a jeho potvrzením; platí pro celou firmu |
 * | potvrdí znovu | nic nového, z jedné šablony platí jedna dohoda |
 * | dohoda ze šablony je ukončená nebo její verze už neplatí | další potvrzení ji znovu nepřidá (#1616: uživatel ji smí zakázat), přidá jen zbylé šablony |
 * | dvě potvrzení téže firmy a oboru najednou | jdou za sebou: zámek se bere dřív, než akce čte šablony a platné dohody |
 * | potvrzuje parťák | odmítne to riziková třída ještě před akcí (`forbidden_for_customer`), nic |
 * | potvrzuje systém nebo řemeslník bez ID | `tradesman_only`, nic |
 * | obor bez šablony | `rule_template_not_found`, nic |
 * | potvrdí firma A | firma B dohody nemá |
 */

const TEMPLATE_FLOORING_IDS = [
    '55e5d35e-7d59-4399-ac20-7d5b7f92fe35',
    'e62df2e3-d860-47d7-bd77-3a9764b33c3d',
    '68ea77af-e335-43ad-8d88-351c351ffda4',
    '14db1c68-29e8-45e0-9836-3e81aa250527',
];

const TEMPLATE_FLOORING = [
    ['free', 'Nabídky urguj po 3 dnech.'],
    ['free', 'Faktury připomínej 3 dny po splatnosti.'],
    ['free', 'Zakázka bez pohybu 10 dní: upozorni mě.'],
    ['free', 'Poptávka bez rozhodnutí 24 h: upozorni mě.'],
];

it('šablona oboru podlahář má přesně čtyři volné dohody z vize 4.1, bez servisu, sezóny a recenzí', function () {
    $templates = app(RuleTemplates::class)->ofTrade('flooring');

    expect(array_map(fn (RuleTemplate $template) => [$template->kind, $template->sentence], $templates))->toBe(TEMPLATE_FLOORING)
        ->and(array_column($templates, 'params'))->toBe([[], [], [], []])
        ->and(array_column($templates, 'scopeType'))->toBe(['company', 'company', 'company', 'company'])
        ->and(array_column($templates, 'id'))->toBe(TEMPLATE_FLOORING_IDS)
        ->and(app(RuleTemplates::class)->ofTrade('plumbing'))->toBe([]);
});

it('šablony oboru se čtou podle pořadí, ne podle toho, jak vznikly', function () {
    // Zápis vlastníka by se commitnul a sdílenou tabulku úklid nečistí, proto transakce s rollbackem; číst se
    // musí tímtéž spojením.
    $owner = DB::connection(Connections::OWNER);
    $default = DB::getDefaultConnection();
    $owner->beginTransaction();
    DB::setDefaultConnection(Connections::OWNER);

    try {
        // Index (trade, position) by pořadí vrátil i bez řazení; bez indexů tabulka vrací řádky, jak vznikly.
        foreach (['enable_indexscan', 'enable_bitmapscan', 'enable_indexonlyscan'] as $plan) {
            $owner->statement("set local {$plan} = off");
        }
        $owner->table('rule_templates')->insert([
            ['id' => (string) Str::uuid7(), 'trade' => 'tiling', 'kind' => 'free', 'scope_type' => 'company', 'params' => '{}', 'canonical_sentence' => 'Druhá.', 'position' => 2],
            ['id' => (string) Str::uuid7(), 'trade' => 'tiling', 'kind' => 'free', 'scope_type' => 'company', 'params' => '{}', 'canonical_sentence' => 'První.', 'position' => 1],
        ]);

        expect(array_column(app(RuleTemplates::class)->ofTrade('tiling'), 'sentence'))->toBe(['První.', 'Druhá.']);
    } finally {
        DB::setDefaultConnection($default);
        $owner->rollBack();
    }
});

it('tabulka šablon je sdílená: bez RLS a bez firmy, aplikace ji smí jen číst', function () {
    $rls = DB::connection(Connections::OWNER)->selectOne("select relrowsecurity from pg_class where oid = 'rule_templates'::regclass");

    expect($rls->relrowsecurity)->toBeFalse()
        ->and(TablePrivileges::for(Roles::APP, 'rule_templates'))->not->toContain('insert', 'update', 'delete', 'truncate')
        ->and(TablePrivileges::for(Roles::APP, 'rule_templates'))->toContain('select')
        ->and(fn () => DB::table('rule_templates')->insert(['id' => (string) Str::uuid7(), 'trade' => 'x', 'kind' => 'free', 'scope_type' => 'company', 'params' => '{}', 'canonical_sentence' => 'Věta.', 'position' => 9]))->toThrow(QueryException::class, 'permission denied');
});

it('po potvrzení řemeslníkem se šablona uloží jako dohody firmy s původem template', function () {
    $a = Companies::create('Hájek podlahy');
    $tradesman = Rules::tradesman($a);
    $templates = array_column(app(RuleTemplates::class)->ofTrade('flooring'), 'id');

    $result = CompanyActions::run($a, new AdoptRuleTemplates('flooring'), actor: $tradesman);
    $versions = $result->data['rule_version_ids'] ?? [];

    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($versions)->toHaveCount(4)
        ->and(array_map(fn (string $id) => array_intersect_key(Rules::stored($a, $id), array_flip(['kind', 'origin', 'origin_ref', 'confirmed_by', 'scope_type', 'scope_id', 'canonical_sentence'])), $versions))->toEqual(array_map(fn (string $template, array $row) => [
            'kind' => $row[0], 'origin' => 'template', 'origin_ref' => $template, 'confirmed_by' => $tradesman->id,
            'scope_type' => 'company', 'scope_id' => $a->id, 'canonical_sentence' => $row[1],
        ], $templates, TEMPLATE_FLOORING))
        ->and(array_column(Rules::allInEffect($a, 'free', new RuleTarget), 1))->toEqualCanonicalizing(array_column(TEMPLATE_FLOORING, 1))
        ->and(CompanyActions::events($a, 'rule.'))->toHaveCount(4);
});

it('opakované potvrzení nic nezdvojí: z jedné šablony platí jedna dohoda', function () {
    $a = Companies::create('Hájek podlahy');
    CompanyActions::run($a, new AdoptRuleTemplates('flooring'), actor: Rules::tradesman($a));

    $again = CompanyActions::run($a, new AdoptRuleTemplates('flooring'), actor: Rules::tradesman($a));

    expect($again->outcome)->toBe(Outcome::Ok)
        ->and($again->data['rule_version_ids'] ?? null)->toBe([])
        ->and(Rules::count($a))->toBe(4);
});

it('dohodu ze šablony, která už neplatí, další potvrzení znovu nepřidá', function () {
    $a = Companies::create('Hájek podlahy');
    $ended = Rules::identity($a, RuleState::Ended);
    $active = Rules::identity($a);
    Rules::run($a, new InsertRow('rule_versions', [...Rules::row($a, $ended, 'free', TEMPLATE_FLOORING[0][1], '[2026-11-01 08:00:00+00,)'), 'origin' => 'template', 'origin_ref' => TEMPLATE_FLOORING_IDS[0]]));
    Rules::run($a, new InsertRow('rule_versions', [...Rules::row($a, $active, 'free', TEMPLATE_FLOORING[1][1], '[2026-11-01 08:00:00+00,2026-11-02 08:00:00+00)'), 'origin' => 'template', 'origin_ref' => TEMPLATE_FLOORING_IDS[1]]));

    $result = CompanyActions::run($a, new AdoptRuleTemplates('flooring'), actor: Rules::tradesman($a));

    expect(array_map(fn (string $id) => Rules::stored($a, $id)['origin_ref'], $result->data['rule_version_ids'] ?? []))->toBe(array_slice(TEMPLATE_FLOORING_IDS, 2));
});

it('zámek firmy a oboru se bere dřív, než akce čte šablony a platné dohody', function () {
    $a = Companies::create('Hájek podlahy');
    $lock = TransactionLock::key('rule_templates_adopt', "{$a->id}:flooring");
    $steps = [];
    DB::listen(function (QueryExecuted $query) use (&$steps, $lock) {
        $step = match (true) {
            str_contains($query->sql, 'pg_advisory_xact_lock') && $query->bindings === [$lock] => 'lock',
            str_starts_with($query->sql, 'select') && str_contains($query->sql, 'rule_templates') => 'templates',
            str_starts_with(ltrim($query->sql), 'select') && str_contains($query->sql, 'from rule_versions') => 'in_effect',
            default => null,
        };
        if ($step !== null && ! in_array($step, $steps, true)) {
            $steps[] = $step;
        }
    });

    CompanyActions::run($a, new AdoptRuleTemplates('flooring'), actor: Rules::tradesman($a));

    expect($steps)->toBe(['lock', 'templates', 'in_effect']);
});

it('šablonu potvrzuje jen řemeslník', function (Closure $actor, string $code) {
    $a = Companies::create('Hájek podlahy');

    $result = CompanyActions::run($a, new AdoptRuleTemplates('flooring'), actor: $actor($a->id));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe($code)
        ->and(Rules::count($a))->toBe(0);
})->with([
    'parťák' => [fn (string $company) => Actor::assistant($company), 'forbidden_for_customer'],
    'systém' => [fn (string $company) => Actor::system($company), 'tradesman_only'],
    'řemeslník bez ID' => [fn (string $company) => new Actor(ActorKind::Tradesman, $company), 'tradesman_only'],
]);

it('obor bez šablony: nic k potvrzení', function () {
    $a = Companies::create('Hájek podlahy');

    $result = CompanyActions::run($a, new AdoptRuleTemplates('plumbing'), actor: Rules::tradesman($a));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe('rule_template_not_found')
        ->and(Rules::count($a))->toBe(0);
});

it('dohody ze šablony má jen firma, která ji potvrdila', function () {
    [$a, $b] = Companies::two();

    CompanyActions::run($a, new AdoptRuleTemplates('flooring'), actor: Rules::tradesman($a));

    expect(Rules::count($a))->toBe(4)
        ->and(Rules::count($b))->toBe(0)
        ->and(Rules::allInEffect($b, 'free', new RuleTarget))->toBe([]);
});
