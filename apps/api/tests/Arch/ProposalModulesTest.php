<?php

use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;

/*
 * Druhy návrhů, navazující kroky, odložené příkazy a subjekty jsou moduly v registrech
 * (CLAUDE.md, zakladatel: „ať pak neděláme if else, ale připojujeme moduly“). Jádro návrhů
 * (vznik, odpověď, navazující krok, exekutor) se podle nich nevětví: nezná jejich jména jako
 * hodnoty v kódu ani jejich třídy. Moduly zná jen service provider, který je registruje.
 */
const PROPOSAL_REGISTRIES = ['Types', 'FollowUps', 'Commands', 'Subjects'];

const PROPOSALS_DIR = 'app/Domain/Proposals';

test('jádro návrhů nezná jména modulů, ty jsou jen v jejich podsložkách', function () {
    $names = RegistryModules::names(PROPOSALS_DIR, PROPOSAL_REGISTRIES);

    expect($names)->toContain('notice', 'question', 'approval', 'remind_once', 'offer_cancel', 'customer_reply', 'room')
        ->and(RegistryModules::literalsInCore(PROPOSALS_DIR, PROPOSAL_REGISTRIES, $names))->toBe([]);
});

test('jádro návrhů neodkazuje na třídy modulů, jen na jejich rozhraní a registry', function () {
    expect(RegistryModules::moduleClassesInCore(PROPOSALS_DIR, PROPOSAL_REGISTRIES, ['ProposalsServiceProvider.php']))->toBe([]);
});

test('jádro návrhů se nevětví přes match ani switch nad druhem, krokem, příkazem či subjektem', function () {
    $violations = [];

    foreach (PhpFiles::under(PROPOSALS_DIR) as $path => $code) {
        if (preg_match('~(match|switch)\s*\(\s*\$[a-zA-Z]+->(type|follow_up|subject_type)\b~', $code) === 1
            || preg_match('~\$[a-zA-Z]+->(type|follow_up|subject_type)\s*===?\s*[\'"]~', $code) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

/*
 * Obsah otázky (věta, předání) je modul v `Types/Question/Contents/<Obsah>` podle
 * diskriminátoru `kind`. Druh otázky se podle tvaru obsahu nevětví: z obsahu čte jen `kind`
 * a nezná třídy ani jména obsahů. Výjimka je `text`: je to i pole odpovědi `{text}`.
 */
const QUESTION_DIR = 'app/Domain/Proposals/Types/Question';

test('otázka se nevětví podle obsahu, obsah je modul v registru podle kind', function () {
    $names = RegistryModules::names(QUESTION_DIR, ['Contents']);
    $branches = [];

    foreach (PhpFiles::under(QUESTION_DIR) as $path => $code) {
        if (! str_contains($path, '/Contents/')
            && preg_match('~(array_key_exists|isset)\s*\([^;]*payload|payload\[\s*[\'"](?!kind[\'"])~', $code) === 1) {
            $branches[] = $path;
        }
    }

    expect($names)->toContain('text', 'handoff')
        ->and(RegistryModules::moduleClassesInCore(QUESTION_DIR, ['Contents'], []))->toBe([])
        ->and(RegistryModules::literalsInCore(QUESTION_DIR, ['Contents'], array_values(array_diff($names, ['text']))))->toBe([])
        ->and($branches)->toBe([]);
});
