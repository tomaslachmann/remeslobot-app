<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Rules\Actions\AdoptRuleTemplates;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Templates\RuleTemplate;
use App\Domain\Rules\Templates\RuleTemplates;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Rules;

/*
 * Šablona dohod oboru (#262): obor podlahář má čtyři výchozí volné dohody z vize 4.1 a po potvrzení řemeslníkem
 * se z nich stanou dohody firmy s původem `template`. Servis, sezóna a recenze v šabloně nejsou.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | šablona oboru podlahář | přesně čtyři volné dohody slovy ticketu, v tomto pořadí |
 * | řemeslník potvrdí všechny | čtyři dohody firmy s původem `template`, odkazem na šablonu a jeho potvrzením; platí pro celou firmu |
 * | potvrdí znovu | nic nového, z jedné šablony platí jedna dohoda |
 * | potvrzuje parťák | odmítne to riziková třída ještě před akcí (`forbidden_for_customer`), nic |
 * | potvrzuje systém | `tradesman_only`, nic |
 * | mezi potvrzenými je neznámé ID | `rule_template_not_found`, nic, ani ze známých |
 * | neznámý obor | žádná šablona |
 * | potvrdí firma A | firma B dohody nemá |
 */

const TEMPLATE_FLOORING = [
    ['free', 'Nabídky urguj po 3 dnech.'],
    ['free', 'Faktury připomínej 3 dny po splatnosti.'],
    ['free', 'Zakázka bez pohybu 10 dní.'],
    ['free', 'Poptávka bez rozhodnutí 24 h.'],
];

/** @return list<string> ID šablon oboru podlahář */
function flooringTemplateIds(): array
{
    return array_map(fn (RuleTemplate $template) => $template->id, app(RuleTemplates::class)->ofTrade('flooring'));
}

it('šablona oboru podlahář má přesně čtyři volné dohody z vize 4.1, bez servisu, sezóny a recenzí', function () {
    $templates = app(RuleTemplates::class)->ofTrade('flooring');

    expect(array_map(fn (RuleTemplate $template) => [$template->kind, $template->sentence], $templates))->toBe(TEMPLATE_FLOORING)
        ->and(array_column($templates, 'params'))->toBe([[], [], [], []])
        ->and(array_column($templates, 'scopeType'))->toBe(['company', 'company', 'company', 'company'])
        ->and(app(RuleTemplates::class)->ofTrade('plumbing'))->toBe([]);
});

it('po potvrzení řemeslníkem se šablona uloží jako dohody firmy s původem template', function () {
    $a = Companies::create('Hájek podlahy');
    $tradesman = Rules::tradesman($a);
    $templates = flooringTemplateIds();

    $result = CompanyActions::run($a, new AdoptRuleTemplates(array_map(strtoupper(...), $templates)), actor: $tradesman);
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
    [$first] = flooringTemplateIds();
    CompanyActions::run($a, new AdoptRuleTemplates([$first]), actor: Rules::tradesman($a));

    $again = CompanyActions::run($a, new AdoptRuleTemplates(flooringTemplateIds()), actor: Rules::tradesman($a));

    expect($again->outcome)->toBe(Outcome::Ok)
        ->and($again->data['rule_version_ids'] ?? [])->toHaveCount(3)
        ->and(Rules::count($a))->toBe(4);
});

it('šablonu potvrzuje jen řemeslník', function (Closure $actor, string $code) {
    $a = Companies::create('Hájek podlahy');

    $result = CompanyActions::run($a, new AdoptRuleTemplates(flooringTemplateIds()), actor: $actor($a->id));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe($code)
        ->and(Rules::count($a))->toBe(0);
})->with([
    'parťák' => [fn (string $company) => Actor::assistant($company), 'forbidden_for_customer'],
    'systém' => [fn (string $company) => Actor::system($company), 'tradesman_only'],
]);

it('neznámá šablona mezi potvrzenými: nevznikne nic, ani ze známých', function (array $extra) {
    $a = Companies::create('Hájek podlahy');

    $result = CompanyActions::run($a, new AdoptRuleTemplates([...flooringTemplateIds(), ...$extra]), actor: Rules::tradesman($a));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe('rule_template_not_found')
        ->and(Rules::count($a))->toBe(0);
})->with([
    'ID, které šablona není' => [[(string) Str::uuid7()]],
    'není UUID' => [['nabidky']],
]);

it('nic k potvrzení: neznámá šablona', function () {
    $a = Companies::create('Hájek podlahy');

    expect(CompanyActions::run($a, new AdoptRuleTemplates([]), actor: Rules::tradesman($a))->data['code'] ?? null)->toBe('rule_template_not_found');
});

it('dohody ze šablony má jen firma, která ji potvrdila', function () {
    [$a, $b] = Companies::two();

    CompanyActions::run($a, new AdoptRuleTemplates(flooringTemplateIds()), actor: Rules::tradesman($a));

    expect(Rules::count($a))->toBe(4)
        ->and(Rules::count($b))->toBe(0)
        ->and(Rules::allInEffect($b, 'free', new RuleTarget))->toBe([]);
});
