<?php

use App\Domain\Assistant\Tools\OpensEnquiry;
use App\Domain\Assistant\Tools\TurnTool;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;

/*
 * Režimy, subjekty, nástroje, rozhodnutí brány, vázaná brána, důvody zálohy i pojistky tahu bez modelu jsou moduly
 * v podsložkách (CLAUDE.md: varianty jako moduly, ne if/else). Jádro tahu (smyčka, deník kroků,
 * kontext, joby, spouštěč) se podle nich nevětví: nezná jejich jména ani třídy; moduly zná jen
 * service provider, který je registruje. Hodnoty režimů a důvodů znají jen jejich enumy.
 */
const ASSISTANT_MODULES = ['Modes', 'Subjects', 'Tools', 'Decisions', 'Gate', 'Fallbacks', 'Skips'];

const ASSISTANT_DIR = 'app/Domain/Assistant';

/** Přístup k vlastnosti, podle které se jádro nesmí větvit, i vnořený a přes `->value`. */
const ASSISTANT_BRANCH_SUBJECT = '\$[a-zA-Z]+(?:->[a-zA-Z]+)*->(mode|reason|decision|kind|subjectType|subject_type|gate_decision)(?:->value)?\b';

test('jádro tahu nezná jména modulů, ty jsou jen v jejich podsložkách a v enumech režimů a důvodů', function () {
    $names = RegistryModules::names(ASSISTANT_DIR, ASSISTANT_MODULES);
    $violations = array_filter(
        RegistryModules::literalsInCore(ASSISTANT_DIR, ASSISTANT_MODULES, $names),
        fn (string $violation) => ! str_starts_with($violation, 'AssistantMode.php:') && ! str_starts_with($violation, 'FallbackReason.php:'),
    );

    expect($names)->toContain('customer', 'room', 'execute', 'reject', 'retries_exhausted')
        ->and(array_values($violations))->toBe([]);
});

/**
 * Pravidla větvení jádra tahu: jedno místo pro test jádra i pro test, že pravidla umí selhat.
 *
 * @return array<string, string>
 */
function assistantBranchRules(): array
{
    $subject = ASSISTANT_BRANCH_SUBJECT;

    return [
        'match nebo switch' => "~(match|switch)\s*\(\s*(true\b|{$subject})~",
        'porovnání s hodnotou' => "~{$subject}\s*[!=]==?\s*(['\"]|[A-Z][A-Za-z]+::)~",
        'hodnota vlevo' => "~(['\"]|[A-Z][A-Za-z]+::[A-Za-z]+)\s*[!=]==?\s*{$subject}~",
        'porovnání ->value' => "~\\$[a-zA-Z]+(?:->[a-zA-Z]+)*->(mode|reason|decision|kind)->value\s*[!=]==?~",
        'in_array' => "~in_array\(\s*{$subject}~",
    ];
}

test('jádro tahu se nevětví podle režimu, důvodu zálohy, rozhodnutí brány ani druhu kroku', function () {
    $rules = assistantBranchRules();
    $module = '~^'.preg_quote(ASSISTANT_DIR, '~').'/('.implode('|', ASSISTANT_MODULES).')/[^/]+/~';
    $violations = [];

    foreach (PhpFiles::under(ASSISTANT_DIR) as $path => $code) {
        $branches = array_filter($rules, fn (string $rule) => preg_match($rule, $code) === 1);

        if (preg_match($module, $path) !== 1 && ($branches !== [] || preg_match('~AssistantMode::[A-Z]~', $code) === 1)) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

test('test větvení umí selhat na obcházkách z review', function (string $code) {
    $caught = array_filter(assistantBranchRules(), fn (string $rule) => preg_match($rule, $code) === 1);

    expect($caught)->not->toBe([]);
})->with([
    'řetězec přes ->value' => ['if ($turn->mode->value === $c) {}'],
    'match (true)' => ['match (true) { default => 1 };'],
    'in_array' => ['in_array($turn->mode, $list, true);'],
    'vnořený přístup' => ['if ($end->turn->mode === AssistantMode::Customer) {}'],
    'hodnota vlevo' => ['if (AssistantMode::Customer === $turn->mode) {}'],
]);

/**
 * Co nástroj parťáka nesmí: postavit si aktéra, nebo strop verdiktu nastavit či vyměnit (review
 * #348 L2). Jedná jen s aktérem z `ToolRun::actor()`, pod stropem brány.
 *
 * @return array<string, string>
 */
function toolActorRules(): array
{
    return [
        'továrna aktéra' => '~\bActor::[a-zA-Z]+\s*\(~',
        'nový aktér' => '~\bnew\s+[A-Za-z\\\\]*Actor\s*\(~',
        'strop verdiktu' => '~->under\s*\(~',
    ];
}

test('nástroje parťáka aktéra nestaví a strop verdiktu nemění', function () {
    // Nástroj se pozná podle typu (i přes značku, která rozšiřuje `TurnTool`), ne podle textu `implements` (review #430 L2).
    // Bez předfiltru textem: nástroj, který značku jen dědí (`extends`), musí projít také (review #430 L4).
    $tools = array_filter([...PhpFiles::under('app'), ...PhpFiles::under('tests/Support')], function (string $path) {
        $class = PhpFiles::classOf($path);

        return class_exists($class) && is_subclass_of($class, TurnTool::class);
    }, ARRAY_FILTER_USE_KEY);
    $violations = array_keys(array_filter($tools, fn (string $code) => array_filter(toolActorRules(), fn (string $rule) => preg_match($rule, PhpFiles::withoutComments($code)) === 1) !== []));

    // Nástroj z `tests/Support` hlídá, že změna kořenů v `PhpFiles::PSR4` nástroje z testů tiše nevyřadí (L5);
    // `InheritedQuestionTool` značku jen dědí a v souboru nemá text `implements`, takže vrácení předfiltru
    // textem test shodí (review #436 kolo 2 L1).
    expect(array_keys($tools))->toContain(
        'app/Domain/Assistant/Tools/AskTradesman/AskTradesmanTool.php',
        'app/Domain/Assistant/Tools/NoteFromCustomer/NoteFromCustomerTool.php',
        'tests/Support/Assistant/MarkedQuestionTool.php',
        'tests/Support/Assistant/InheritedQuestionTool.php',
    )
        ->and($violations)->toBe([]);
});

test('test aktéra nástrojů umí selhat', function (string $code) {
    expect(array_filter(toolActorRules(), fn (string $rule) => preg_match($rule, $code) === 1))->not->toBe([]);
})->with([
    'odebraný strop' => ['$this->actions->run($run->actor()->under(VerdictCeiling::explicit()), $action);'],
    'vlastní parťák' => ['$this->actions->run(Actor::assistant($run->turn->companyId), $action);'],
    'nový aktér' => ['$actor = new Actor(ActorKind::Assistant, $companyId);'],
    'plné jméno' => ['$actor = new \\App\\Domain\\Actions\\Actor(ActorKind::Assistant, $companyId);'],
]);

test('nástroj, který zakládá poptávku, říká její klíč: po vrácení přiřazení se podle něj dohledá (#738)', function () {
    // Poptávku zakládá akce `OpenEnquiry` přímo, sdílené místo poptávky (#1188), nebo nástroj nové poptávky,
    // kterého jiný nástroj použije.
    $rule = '~\\bnew\\s+(?:\\\\?App\\\\Domain\\\\Jobs\\\\Actions\\\\)?OpenEnquiry\\s*\\(|\\bOpenEnquiryTool\\b|\\bEnquiryOfTurn\\b~';
    $openers = array_keys(array_filter(PhpFiles::under('app'), function (string $code, string $path) use ($rule) {
        $class = PhpFiles::classOf($path);

        return class_exists($class) && is_subclass_of($class, TurnTool::class) && preg_match($rule, PhpFiles::withoutComments($code)) === 1;
    }, ARRAY_FILTER_USE_BOTH));
    $silent = array_values(array_filter($openers, fn (string $path) => ! is_subclass_of(PhpFiles::classOf($path), OpensEnquiry::class)));

    expect($openers)->toContain(
        'app/Domain/Assistant/Tools/CreateAppointment/CreateAppointmentTool.php',
        'app/Domain/Assistant/Tools/OpenEnquiry/OpenEnquiryTool.php',
        'app/Domain/Assistant/Tools/SaveJobAddress/SaveJobAddressTool.php',
    )
        ->and($silent)->toBe([]);
});
