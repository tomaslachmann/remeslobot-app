<?php

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\NoteTool;
use Tests\Support\Assistant\ToolClasses;
use Tests\Support\Risk\ChangePriceList;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\RiskTool;

/*
 * Katalog nástrojů a režimy (#345, návrh §1.3, §1.7, §2.1): stropy volání podle režimu, jeden
 * nástroj na odpověď v režimech zákazníka, rozpočet strict schémat každého režimu a v režimech
 * zákazníka jen čtení, otázky a úkony vůči zákazníkovi; zápis bez dopadu ven jen
 * `note_from_customer`.
 */

/** Strop volání nástrojů podle režimu (návrh §1.3); režim, který tu není, je chyba. */
const MODE_CALL_LIMITS = ['customer' => 5, 'phone' => 5, 'tradesman' => 8];

/** Režimy zákazníka: jeden nástroj na odpověď modelu (návrh §1.3). */
const CUSTOMER_MODES = ['customer', 'phone'];

it('strop volání nástrojů a paralelní volání podle režimu: zákazník a telefon 5 a jedno na odpověď, řemeslník 8', function () {
    $registry = app(TurnModes::class);
    $modes = array_combine($registry->names(), $registry->all());
    $limits = array_map(fn (TurnMode $mode) => $mode->toolCallLimit(), $modes);
    $parallel = array_map(fn (TurnMode $mode) => $mode->parallelToolCalls(), array_intersect_key($modes, array_flip(CUSTOMER_MODES)));

    expect($modes)->toHaveKey('customer')
        ->and($limits)->toBe(array_intersect_key(MODE_CALL_LIMITS, $limits))
        ->and(array_diff_key($limits, MODE_CALL_LIMITS))->toBe([])
        ->and(array_filter($parallel))->toBe([]);
});

/**
 * Seznam nástrojů každého režimu (#345, #212); nový nástroj nebo režim se tu připíše vědomě.
 * Zbytek katalogu v1 (`hold_survey`, `propose_*`, `note_from_customer`, čtecí nástroje subjektu)
 * čeká na rozhodnutí zakladatele v #345.
 */
const MODE_TOOLS = [
    'tradesman' => ['ask_tradesman'],
    'customer' => ['ask_tradesman'],
    'phone' => ['ask_tradesman'],
    'watcher' => ['ask_tradesman'],
    'dictation' => [],
];

it('každý režim má připnutý seznam nástrojů', function () {
    $tools = app(TurnTools::class);
    $lists = array_combine(
        array_map(fn (AssistantMode $mode) => $mode->value, AssistantMode::cases()),
        array_map(fn (AssistantMode $mode) => array_map(fn (TurnTool $tool) => $tool->name(), $tools->forMode($mode)), AssistantMode::cases()),
    );

    expect($lists)->toBe(MODE_TOOLS);
});

it('strict schémata každého režimu se vejdou do rozpočtu jednoho requestu', function (AssistantMode $mode) {
    expect(app(TurnTools::class)->budget($mode)->violations())->toBe([]);
})->with(AssistantMode::cases());

it('katalog, jehož strict schémata se do rozpočtu režimu nevejdou, je chyba registrace', function () {
    $strict = array_map(fn (int $i) => new StrictCatalogTool('strict_'.chr(96 + $i)), range(1, 13));

    expect(fn () => new TurnTools($strict))->toThrow(LogicException::class, 'Nástroje režimu customer se nevejdou do rozpočtu schémat: 13 strict nástrojů, nejvýš 12.');
});

it('režimy zákazníka mají jen čtení, otázky a úkony vůči zákazníkovi; zápis bez dopadu ven jen note_from_customer', function () {
    expect(ToolClasses::customerViolations(app(TurnTools::class)))->toBe([]);
});

it('test allowlistu režimů zákazníka umí selhat: zápis bez dopadu ven a ceník neprojdou, čtení a závazek ano', function () {
    $tools = new TurnTools([
        app(NoteTool::class),
        new LookupTool,
        new RiskTool('price_list', ChangePriceList::class),
        new RiskTool('commit', CommitToCustomer::class),
    ]);

    expect(ToolClasses::customerViolations($tools))->toEqualCanonicalizing(['write_note' => 'write_internal', 'price_list' => 'forbidden_for_customer']);
});

/** Strict nástroj zákaznického režimu jen pro test rozpočtu. */
final readonly class StrictCatalogTool implements TurnTool
{
    public function __construct(private string $name) {}

    public function name(): string
    {
        return $this->name;
    }

    public function definition(): Tool
    {
        return new Tool($this->name, 'Test rozpočtu.', '{"type":"object","properties":{},"additionalProperties":false}', strict: true);
    }

    public function riskType(): string
    {
        return LookupTool::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return new ToolOutcome('');
    }
}
