<?php

use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;

/*
 * Režimy, subjekty, nástroje, rozhodnutí brány i vázaná brána jsou moduly v podsložkách
 * (CLAUDE.md: varianty jako moduly, ne if/else). Jádro tahu (smyčka, deník kroků, kontext,
 * job, spouštěč) se podle nich nevětví: nezná jejich jména ani třídy; moduly zná jen service
 * provider, který je registruje. Hodnoty režimů zná jen jejich enum.
 */
const ASSISTANT_MODULES = ['Modes', 'Subjects', 'Tools', 'Decisions', 'Gate'];

const ASSISTANT_DIR = 'app/Domain/Assistant';

test('jádro tahu nezná jména modulů, ty jsou jen v jejich podsložkách a v enumu režimů', function () {
    $names = RegistryModules::names(ASSISTANT_DIR, ASSISTANT_MODULES);
    $violations = array_filter(
        RegistryModules::literalsInCore(ASSISTANT_DIR, ASSISTANT_MODULES, $names),
        fn (string $violation) => ! str_starts_with($violation, 'AssistantMode.php:'),
    );

    expect($names)->toContain('customer', 'room', 'execute', 'reject')
        ->and(array_values($violations))->toBe([]);
});

test('jádro tahu neodkazuje na třídy modulů, jen na jejich rozhraní a registry', function () {
    expect(RegistryModules::moduleClassesInCore(ASSISTANT_DIR, ASSISTANT_MODULES, ['AssistantServiceProvider.php']))->toBe([]);
});

test('jádro tahu se nevětví podle režimu, rozhodnutí brány ani druhu kroku', function () {
    $subject = '\$[a-zA-Z]+->(mode|decision|kind|subjectType|subject_type|gate_decision)\b';
    $violations = [];

    foreach (PhpFiles::under(ASSISTANT_DIR) as $path => $code) {
        if (preg_match("~(match|switch)\s*\(\s*{$subject}~", $code) === 1
            || preg_match("~{$subject}\s*[!=]==?\s*(['\"]|[A-Z][A-Za-z]+::)~", $code) === 1
            || (! str_contains($path, '/Modes/') && preg_match('~AssistantMode::[A-Z]~', $code) === 1)) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});
