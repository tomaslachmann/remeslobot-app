<?php

use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;

/*
 * Režimy, subjekty, nástroje, rozhodnutí brány, vázaná brána i důvody zálohy jsou moduly
 * v podsložkách (CLAUDE.md: varianty jako moduly, ne if/else). Jádro tahu (smyčka, deník kroků,
 * kontext, joby, spouštěč) se podle nich nevětví: nezná jejich jména ani třídy; moduly zná jen
 * service provider, který je registruje. Hodnoty režimů a důvodů znají jen jejich enumy.
 */
const ASSISTANT_MODULES = ['Modes', 'Subjects', 'Tools', 'Decisions', 'Gate', 'Fallbacks'];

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

test('jádro tahu neodkazuje na třídy modulů, jen na jejich rozhraní a registry', function () {
    expect(RegistryModules::moduleClassesInCore(ASSISTANT_DIR, ASSISTANT_MODULES, ['AssistantServiceProvider.php']))->toBe([]);
});

test('jádro tahu se nevětví podle režimu, důvodu zálohy, rozhodnutí brány ani druhu kroku', function () {
    $subject = ASSISTANT_BRANCH_SUBJECT;
    $rules = [
        "~(match|switch)\s*\(\s*(true\b|{$subject})~",
        "~{$subject}\s*[!=]==?\s*(['\"]|[A-Z][A-Za-z]+::)~",
        "~(['\"]|[A-Z][A-Za-z]+::[A-Za-z]+)\s*[!=]==?\s*{$subject}~",
        "~\\$[a-zA-Z]+(?:->[a-zA-Z]+)*->(mode|reason|decision|kind)->value\s*[!=]==?~",
        "~in_array\(\s*{$subject}~",
    ];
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
    $subject = ASSISTANT_BRANCH_SUBJECT;
    $caught = preg_match("~(match|switch)\s*\(\s*(true\b|{$subject})~", $code) === 1
        || preg_match("~\\$[a-zA-Z]+(?:->[a-zA-Z]+)*->(mode|reason|decision|kind)->value\s*[!=]==?~", $code) === 1
        || preg_match("~in_array\(\s*{$subject}~", $code) === 1
        || preg_match("~{$subject}\s*[!=]==?\s*(['\"]|[A-Z][A-Za-z]+::)~", $code) === 1;

    expect($caught)->toBeTrue();
})->with([
    'řetězec přes ->value' => ['if ($turn->mode->value === $c) {}'],
    'match (true)' => ['match (true) { default => 1 };'],
    'in_array' => ['in_array($turn->mode, $list, true);'],
    'vnořený přístup' => ['if ($end->turn->mode === AssistantMode::Customer) {}'],
]);

test('odchozí zprávu zákazníkovi skládá jen hranice CustomerOutbox: obsah je šablona, nebo schválená odpověď', function () {
    $violations = [];

    foreach (PhpFiles::under('app') as $path => $code) {
        if (preg_match('~new\s+OutboundMessage\s*\(~', $code) === 1 && ! str_ends_with($path, 'Rooms/Outbound/CustomerOutbox.php')) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});
