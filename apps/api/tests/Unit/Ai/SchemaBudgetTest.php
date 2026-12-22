<?php

use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\Tool;
use App\Domain\Evals\Cases\CaseFile;
use App\Domain\Evals\Kinds\Reply\ReplyCase;
use App\Domain\Evals\Kinds\Reply\ReplyKind;
use Illuminate\Container\Container;

/*
 * Rozpočet strict schémat na request v průniku poskytovatelů (H5, návrh §1.7): nejvýš 12 strict
 * nástrojů, 0 volitelných a 10 union parametrů (nullable pole je union), a strop odhadu velikosti, nad kterým
 * Anthropic odmítl gramatiku (oprava #1073).
 */

/**
 * Strict nástroj s danými vlastnostmi; všechny jsou povinné, pokud `$optional` neřekne jinak.
 *
 * @param  array<string, mixed>  $properties
 * @param  list<string>  $optional
 */
function strictTool(string $name, array $properties = ['text' => ['type' => 'string']], array $optional = [], bool $strict = true): Tool
{
    $schema = [
        'type' => 'object',
        'properties' => (object) $properties,
        'required' => array_values(array_diff(array_keys($properties), $optional)),
        'additionalProperties' => false,
    ];

    return new Tool($name, 'Nástroj.', (string) json_encode($schema), $strict);
}

/**
 * @return list<Tool>
 */
function strictTools(int $count): array
{
    return array_map(fn (int $i) => strictTool("nastroj_{$i}"), range(1, $count));
}

/**
 * Vlastnosti, z nichž `$count` je nullable (union).
 *
 * @return array<string, mixed>
 */
function nullableProperties(int $count): array
{
    $properties = [];
    foreach (range(1, $count) as $i) {
        $properties["pole_{$i}"] = $i % 2 === 0 ? ['type' => ['string', 'null']] : ['anyOf' => [['type' => 'integer'], ['type' => 'null']]];
    }

    return $properties;
}

it('vejde se na hranici: 12 strict nástrojů, 0 volitelných, 10 union parametrů', function () {
    $tools = [...strictTools(11), strictTool('reply_customer', nullableProperties(10))];

    expect(SchemaBudget::of($tools)->violations())->toBe([]);
});

it('selže nad 12 strict nástroji', function () {
    expect(SchemaBudget::of(strictTools(13))->violations())->toBe(['13 strict nástrojů, nejvýš 12']);
});

it('selže na prvním volitelném parametru, i hluboko ve schématu', function (array $properties, array $optional) {
    expect(SchemaBudget::of([strictTool('propose_invoice', $properties, $optional)])->violations())->toBe(['1 volitelných parametrů, nejvýš 0']);
})->with([
    'na nejvyšší úrovni' => [['text' => ['type' => 'string'], 'poznamka' => ['type' => 'string']], ['poznamka']],
    'v položce pole' => [['radky' => ['type' => 'array', 'items' => [
        'type' => 'object',
        'properties' => ['mnozstvi' => ['type' => 'number'], 'jednotka' => ['type' => 'string']],
        'required' => ['mnozstvi'],
        'additionalProperties' => false,
    ]]], []],
]);

it('selže nad 10 union parametry; nullable pole i anyOf se počítají napříč strict nástroji a schématem odpovědi', function () {
    $output = new OutputSchema('delta', (string) json_encode([
        'type' => 'object',
        'properties' => ['zmeny' => ['type' => 'array', 'items' => [
            'type' => 'object',
            'properties' => ['hodnota' => ['anyOf' => [['type' => 'string'], ['type' => 'number']]]],
            'required' => ['hodnota'],
            'additionalProperties' => false,
        ]]],
        'required' => ['zmeny'],
        'additionalProperties' => false,
    ]));
    $budget = SchemaBudget::of([strictTool('a', nullableProperties(6)), strictTool('b', nullableProperties(4))], $output);

    expect([$budget->strictTools, $budget->optionalParameters, $budget->unionParameters])->toBe([2, 0, 11])
        ->and($budget->violations())->toBe(['11 union parametrů (nullable pole včetně), nejvýš 10']);
});

it('strop velikosti strict schémat: podschémata a hodnoty výčtů napříč nástroji, popisy se nepočítají', function () {
    // Kořen + pole = 2 podschémata; výčet se dvěma hodnotami přidá 2.
    $fields = function (int $count, string $description): array {
        $properties = [];
        for ($i = 1; $i <= $count; $i++) {
            $properties["pole_{$i}"] = ['type' => 'string', 'enum' => ['a', 'b'], 'description' => $description];
        }

        return $properties;
    };
    $limit = SchemaBudget::MAX_SCHEMA_SIZE;
    $fitting = [strictTool('a', $fields(intdiv($limit - 2, 3), 'Krátký.')), strictTool('b', $fields(0, ''))];
    $long = [strictTool('a', $fields(intdiv($limit - 2, 3), str_repeat('Dlouhý popis. ', 200))), strictTool('b', $fields(0, ''))];

    expect(SchemaBudget::of($fitting)->schemaSize)->toBeLessThanOrEqual($limit)
        ->and(SchemaBudget::of($fitting)->violations())->toBe([])
        ->and(SchemaBudget::of($long)->schemaSize)->toBe(SchemaBudget::of($fitting)->schemaSize)
        ->and(SchemaBudget::of([...$fitting, strictTool('c', $fields(1, ''))])->violations())->toBe([sprintf('%d velikost strict schémat (odhad: podschémata, hodnoty výčtů a typy), nejvýš %d (strop zvýšit jen po živém volání zákaznického tahu, zmenšit gramatiku #104)', SchemaBudget::of($fitting)->schemaSize + 4, $limit)]);
});

it('odhad velikosti počítá i typ navíc v poli; klíčová slova, která odhad nezná, strict schéma mít nesmí, nestrict ano (review #1389 L4)', function () {
    $nullable = SchemaBudget::of([strictTool('a', ['pole' => ['type' => ['string', 'null']]])]);
    $plain = SchemaBudget::of([strictTool('a', ['pole' => ['type' => 'string']])]);
    $keywords = fn (bool $strict) => SchemaBudget::of([strictTool('a', [
        'text' => ['type' => 'string', 'maxLength' => 10, 'format' => 'date-time'],
        'list' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string', 'pattern' => '^a$']],
        'number' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10, 'multipleOf' => 2],
        'exclusive' => ['type' => 'integer', 'exclusiveMinimum' => 0, 'exclusiveMaximum' => 11],
    ], strict: $strict)]);

    expect($nullable->schemaSize - $plain->schemaSize)->toBe(1)
        ->and($keywords(true)->violations())->toBe(['9 klíčových slov mimo odhad velikosti (maxLength, minLength, minItems, maxItems, pattern, format, minimum, maximum, exclusiveMinimum, exclusiveMaximum, multipleOf), nejvýš 0'])
        ->and($keywords(false)->violations())->toBe([]);
});

// 86 ověřeno živě 16. 12. 2026 v PR #2041; 87 přidává druh tvrzení invoice_lines (#635), živé volání je podmínkou sloučení PR #2099.
// 88 přidává téma payment ve výčtu topic_kind tvrzení handoff (#1522), živé volání je podmínkou sloučení PR #2218.
it('strop odpovídá zákaznickému tahu se sdílenou větví tvrzení včetně invoice_lines (#635) a s tématem payment (#1522)', function () {
    expect(SchemaBudget::MAX_SCHEMA_SIZE)->toBe(88);
});

it('nestrict nástroje do rozpočtu nepatří', function () {
    $loose = strictTool('search_price_list', [...nullableProperties(20), 'query' => ['type' => 'string']], ['query'], strict: false);

    expect(SchemaBudget::of([...strictTools(12), $loose])->violations())->toBe([]);
});

// Případy `turn` berou nástroje z režimu; jejich rozpočet hlídá test katalogu režimů.
it('každý případ eval sady s vlastním promptem (`reply`) se do rozpočtu vejde', function (string $path) {
    $case = (new ReplyKind(new Container))->parse(CaseFile::read($path));
    assert($case instanceof ReplyCase);

    expect(SchemaBudget::of($case->prompt->tools, $case->prompt->outputSchema)->violations())->toBe([]);
})->with(fn () => array_values(array_filter(
    glob(__DIR__.'/../../../evals/cases/*.yaml') ?: [],
    fn (string $path) => (CaseFile::read($path)->data['kind'] ?? null) === 'reply',
)));
