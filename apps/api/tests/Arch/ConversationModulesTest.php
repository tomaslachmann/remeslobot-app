<?php

use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;

/*
 * Druhy záznamů a druhy bloků rozhovoru jsou moduly v registru (CLAUDE.md: varianty jako moduly). Jádro
 * rozhovoru (zápis, čtení, záznam, stream) se podle druhu nevětví: nezná jména ani třídy druhů,
 * moduly zná jen service provider, který je registruje.
 */
const CONVERSATION_DIR = 'app/Domain/Conversation';

const CONVERSATION_REGISTRIES = ['Kinds', 'Blocks'];

test('jádro rozhovoru nezná jména druhů záznamů, ty jsou jen v jejich podsložkách', function () {
    $names = RegistryModules::names(CONVERSATION_DIR, CONVERSATION_REGISTRIES);

    expect($names)->toContain('text_user', 'text_assistant', 'block', 'proposal_ref', 'step_ref')
        ->and($names)->toContain('schedule_day', 'schedule_week', 'schedule_month', 'free_time', 'visits')
        ->and(RegistryModules::literalsInCore(CONVERSATION_DIR, CONVERSATION_REGISTRIES, $names))->toBe([]);
});

test('jádro rozhovoru neodkazuje na třídy druhů, jen na jejich rozhraní a registr', function () {
    expect(RegistryModules::moduleClassesInCore(CONVERSATION_DIR, CONVERSATION_REGISTRIES, ['ConversationServiceProvider.php']))->toBe([]);
});

test('jádro rozhovoru se nevětví přes match ani switch nad druhem záznamu', function () {
    $violations = [];

    foreach (PhpFiles::under(CONVERSATION_DIR) as $path => $code) {
        if (preg_match('~(match|switch)\s*\(\s*\$[a-zA-Z]+->kind\b~', $code) === 1
            || preg_match('~\$[a-zA-Z]+->kind\s*===?\s*[\'"]~', $code) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});
