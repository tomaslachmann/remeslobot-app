<?php

use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;

/*
 * Druhy dohod a typy rozsahu jsou moduly v registrech (CLAUDE.md: varianty jako moduly). Jádro
 * dohod (zápis, nahrazení, výběr platné dohody) se podle druhu ani rozsahu nevětví: nezná jména
 * ani třídy modulů, moduly zná jen service provider, který je registruje.
 */
const RULES_DIR = 'app/Domain/Rules';

const RULES_REGISTRIES = ['Kinds', 'Scopes'];

test('jádro dohod nezná jména druhů ani rozsahů, ty jsou jen v jejich podsložkách', function () {
    $names = RegistryModules::names(RULES_DIR, RULES_REGISTRIES);

    expect($names)->toContain('never_initiate', 'tone', 'company', 'role', 'group', 'person', 'job')
        ->and(RegistryModules::literalsInCore(RULES_DIR, RULES_REGISTRIES, $names))->toBe([]);
});

test('jádro dohod neodkazuje na třídy druhů ani rozsahů, jen na jejich rozhraní a registry', function () {
    expect(RegistryModules::moduleClassesInCore(RULES_DIR, RULES_REGISTRIES, ['RulesServiceProvider.php']))->toBe([]);
});

test('jádro dohod se nevětví přes match ani switch nad druhem nebo rozsahem', function () {
    $violations = [];

    foreach (PhpFiles::under(RULES_DIR) as $path => $code) {
        if (preg_match('~(match|switch)\s*\(\s*\$[a-zA-Z]+->(kind|scope_?[tT]ype)\b~', $code) === 1
            || preg_match('~\$[a-zA-Z>-]+->(kind|scope_?[tT]ype)\s*===?\s*[\'"]~', $code) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});
