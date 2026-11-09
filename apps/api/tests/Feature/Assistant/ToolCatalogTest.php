<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\JobStatus\JobStatusTool;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\OpenJobs\OpenJobsTool;
use App\Domain\Assistant\Tools\TradesmanQuestionTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Actions\RaiseProposal;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\MarkedQuestionTool;
use Tests\Support\Assistant\NoteTool;
use Tests\Support\Assistant\StrictCatalogTool;
use Tests\Support\Assistant\ToolClasses;
use Tests\Support\Risk\ChangePriceList;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\RiskTool;

/*
 * Katalog nástrojů a režimy (#345, návrh §1.3, §1.7, §2.1): stropy volání podle režimu, jeden
 * nástroj na odpověď v režimech zákazníka, rozpočet strict schémat každého režimu a v režimech
 * zákazníka jen čtení, otázky a úkony vůči zákazníkovi; zápis bez dopadu ven jen
 * `note_from_customer` a `open_enquiry` (#445).
 */

/**
 * Strop volání nástrojů podle režimu (návrh §1.3); režim, který tu není, je chyba. V produkci je
 * dnes registrovaný `customer`, `tradesman`, `dictation` (bez nástrojů, #268) a `watcher` (kostra,
 * #222): `phone` test ověří, až se jeho režim zaregistruje.
 */
const MODE_CALL_LIMITS = ['customer' => 5, 'phone' => 5, 'tradesman' => 8, 'dictation' => 0, 'watcher' => 4];

/** Režimy zákazníka: jeden nástroj na odpověď modelu (návrh §1.3). */
const CUSTOMER_MODES = ['customer', 'phone'];

it('strop volání a paralelní volání registrovaných režimů: zákazník 5 a jedno na odpověď (telefon 5 a řemeslník 8 až s jejich režimem)', function () {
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
 * Nástroj podržení termínu `hold_appointment` (G1, G2, G5), nová poptávka `open_enquiry` (#445), poznámka od zákazníka `note_from_customer`
 * (G3) a čtecí nástroje subjektu `open_jobs`, `job_status` (část 4c, zakladatel 4. 11. 2026: „Jen
 * customer a phone“) a `free_slots` (#435) jsou v režimech zákazníka. Samostatný `propose_*` v1 nemá
 * (G4): návrh vzniká rozhodnutím brány „navrhni“, explicitní `propose_*` přijdou s doménami
 * (#226, #284/#261, #48). `reply_customer` (#623) je zatím jen v režimu zákazník: telefon přinese #632;
 * řemeslník má vlastní `draft_customer_message` (#631).
 */
const MODE_TOOLS = [
    'tradesman' => ['ask_for_decision', 'close_handoff', 'day_schedule', 'draft_customer_message', 'free_time', 'month_schedule', 'name_person', 'person_contact', 'visits', 'week_schedule', 'withdraw_proposal'],
    'customer' => ['ask_tradesman', 'free_slots', 'hold_appointment', 'job_status', 'note_from_customer', 'open_enquiry', 'open_jobs', 'reply_customer'],
    'phone' => ['ask_tradesman', 'free_slots', 'hold_appointment', 'job_status', 'note_from_customer', 'open_enquiry', 'open_jobs'],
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

it('režimy zákazníka mají jen čtení, otázky a úkony vůči zákazníkovi; zápis bez dopadu ven jen note_from_customer a open_enquiry', function () {
    $tools = app(TurnTools::class);
    $writeInternal = fn (AssistantMode $mode) => array_values(array_map(
        fn (TurnTool $tool) => $tool->name(),
        array_filter($tools->forMode($mode), fn (TurnTool $tool) => ToolClasses::of($tool) === 'write_internal'),
    ));

    // Kritérium #345: allowlist `customer`/`phone` pro `write_internal`: `note_from_customer` (G3)
    // a nová poptávka `open_enquiry` (#445, zakladatel: „Ano, z každé nové žádosti“).
    expect(ToolClasses::customerViolations($tools))->toBe([])
        ->and($writeInternal(AssistantMode::Customer))->toBe([NoteFromCustomerTool::NAME, OpenEnquiryTool::NAME])
        ->and($writeInternal(AssistantMode::Phone))->toBe([NoteFromCustomerTool::NAME, OpenEnquiryTool::NAME]);
});

it('čtecí nástroje subjektu open_jobs, job_status a free_slots mají třídu čtení (část 4c #345, #435)', function () {
    $tools = app(TurnTools::class);

    expect(ToolClasses::of($tools->get(OpenJobsTool::NAME)))->toBe('read')
        ->and(ToolClasses::of($tools->get(JobStatusTool::NAME)))->toBe('read')
        ->and(ToolClasses::of($tools->get(FreeSlotsTool::NAME)))->toBe('read');
});

it('ask_tradesman i ask_for_decision jsou třída otázka řemeslníkovi (návrh §1.4), ne zápis bez dopadu ven', function (string $tool) {
    // Rozhodnutí manažera k #379 S5: otázka není zápis bez dopadu ven; ten je v allowlistu jen `note_from_customer` a `open_enquiry` (#445).
    expect(ToolClasses::of(app(TurnTools::class)->get($tool)))->toBe('ask');
})->with([AskTradesmanTool::NAME, AskForDecisionTool::NAME]);

it('nástroj se značkou otázky řemeslníkovi má typ rizika RaiseProposal; značka s jiným typem třídu otázky nedá (review #379 L1)', function () {
    $marked = array_filter(app(TurnTools::class)->all(), fn (TurnTool $tool) => $tool instanceof TradesmanQuestionTool);
    $tools = new TurnTools([
        new MarkedQuestionTool('marked_question', RaiseProposal::class),
        new MarkedQuestionTool('marked_commit', CommitToCustomer::class),
        new MarkedQuestionTool('marked_price_list', ChangePriceList::class),
    ]);

    expect($marked)->not->toBe([])
        ->and(array_filter($marked, fn (TurnTool $tool) => $tool->riskType() !== RaiseProposal::class))->toBe([])
        ->and(array_combine($tools->names(), array_map(fn (TurnTool $tool) => ToolClasses::of($tool), $tools->all())))
        ->toEqual(['marked_question' => 'ask', 'marked_commit' => 'outbound', 'marked_price_list' => 'forbidden_for_customer']);
});

it('test allowlistu režimů zákazníka umí selhat: zápis bez dopadu ven a ceník neprojdou, čtení a závazek ano', function () {
    $tools = new TurnTools([
        app(NoteTool::class),
        new LookupTool,
        new RiskTool('price_list', ChangePriceList::class),
        new RiskTool('commit', CommitToCustomer::class),
        // Návrh bez značky otázky řemeslníkovi je zápis bez dopadu ven; projde jen z allowlistu (review #379 L3).
        new RiskTool('raise_note', RaiseProposal::class),
        new RiskTool('note_from_customer', RaiseProposal::class),
    ]);

    expect(ToolClasses::customerViolations($tools))->toEqualCanonicalizing(['write_note' => 'write_internal', 'price_list' => 'forbidden_for_customer', 'raise_note' => 'write_internal'])
        ->and(ToolClasses::of($tools->get('note_from_customer')))->toBe('write_internal');
});
