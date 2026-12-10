<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use Tests\Support\Assistant\ToolClasses;
use Tests\TestCase;

/*
 * Řemeslník a zákazník nemají společné nástroje (#715, zakladatel k #707: „zákazník a řemeslník
 * nemůžou mozna za na nejake vyjimky mit spolecne nastroje“): s každým se mluví jinak, proto má
 * každá strana vlastní popis i schéma. Strana zákazníka jsou režimy zákazník a telefon.
 */

uses(TestCase::class);

/** Výjimky: `jméno nástroje => důvod`. Nástroj sem patří jen s důvodem, proč musí být na obou stranách. */
const TOOLS_ON_BOTH_SIDES = [
    'calculate_date' => 'Čisté počítání s daty (#1896): nečte data firmy ani zákazníka, jen kalendář svátků, a dny a data se pletou v obou rozhovorech stejně; výklad orchestrátora k potvrzení zakladatelem.',
];

/**
 * Jména nástrojů, které má současně režim řemeslníka i režim strany zákazníka.
 *
 * @param  list<TurnTool>  $tools
 * @return list<string>
 */
function toolsOnBothSides(array $tools): array
{
    $has = fn (TurnTool $tool, AssistantMode $mode) => in_array($mode, $tool->modes(), true);
    $both = array_filter($tools, fn (TurnTool $tool) => $has($tool, AssistantMode::Tradesman)
        && array_filter(ToolClasses::CUSTOMER_MODES, fn (AssistantMode $mode) => $has($tool, $mode)) !== []);

    return array_values(array_map(fn (TurnTool $tool) => $tool->name(), $both));
}

test('žádný nástroj parťáka nemá režim řemeslníka i zákazníka; výjimky jen na seznamu s důvodem', function () {
    $both = toolsOnBothSides(app(TurnTools::class)->all());
    sort($both);
    $listed = array_keys(TOOLS_ON_BOTH_SIDES);
    sort($listed);

    expect($both)->toBe($listed)
        ->and(array_filter(TOOLS_ON_BOTH_SIDES, fn (string $reason) => trim($reason) === ''))->toBe([]);
});

test('kontrola stran umí selhat a nástroj jedné strany nechá být', function (array $modes, array $expected) {
    $tool = Mockery::mock(TurnTool::class);
    $tool->allows('name')->andReturn('shared_tool');
    $tool->allows('modes')->andReturn($modes);

    expect(toolsOnBothSides([$tool]))->toBe($expected);
})->with([
    'řemeslník a zákazník' => [[AssistantMode::Tradesman, AssistantMode::Customer], ['shared_tool']],
    'řemeslník a telefon' => [[AssistantMode::Tradesman, AssistantMode::Phone], ['shared_tool']],
    'jen řemeslník' => [[AssistantMode::Tradesman], []],
    'zákazník, telefon a Hlídač' => [[AssistantMode::Customer, AssistantMode::Phone, AssistantMode::Watcher], []],
]);
