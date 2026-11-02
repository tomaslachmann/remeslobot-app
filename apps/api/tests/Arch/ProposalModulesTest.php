<?php

use Tests\Support\Arch\RegistryModules;

/*
 * Druhy návrhů, navazující kroky, odložené příkazy a subjekty jsou moduly v registrech
 * (CLAUDE.md, zakladatel: „ať pak neděláme if else, ale připojujeme moduly“). Jádro návrhů
 * (vznik, odpověď, navazující krok, exekutor) se podle nich nevětví: nezná jejich jména jako
 * hodnoty v kódu ani jejich třídy. Moduly zná jen service provider, který je registruje.
 */
const PROPOSAL_REGISTRIES = ['Types', 'FollowUps', 'Commands', 'Subjects'];

test('jádro návrhů nezná jména modulů, ty jsou jen v jejich podsložkách', function () {
    $root = (string) realpath(__DIR__.'/../../app/Domain/Proposals');
    $names = RegistryModules::names($root, 'App\\Domain\\Proposals', PROPOSAL_REGISTRIES);

    expect($names)->toContain('notice', 'question', 'approval', 'remind_once', 'offer_cancel', 'customer_reply', 'room')
        ->and(RegistryModules::literalsInCore($root, PROPOSAL_REGISTRIES, $names))->toBe([]);
});

test('jádro návrhů neodkazuje na třídy modulů, jen na jejich rozhraní a registry', function () {
    $root = (string) realpath(__DIR__.'/../../app/Domain/Proposals');

    expect(RegistryModules::moduleClassesInCore($root, 'App\\Domain\\Proposals', PROPOSAL_REGISTRIES, ['ProposalsServiceProvider.php']))->toBe([]);
});

test('jádro návrhů se nevětví přes match ani switch nad druhem, krokem, příkazem či subjektem', function () {
    $root = (string) realpath(__DIR__.'/../../app/Domain/Proposals');
    $violations = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $code = (string) file_get_contents((string) $file->getRealPath());

        if (preg_match('~(match|switch)\s*\(\s*\$[a-zA-Z]+->(type|follow_up|subject_type)\b~', $code) === 1
            || preg_match('~\$[a-zA-Z]+->(type|follow_up|subject_type)\s*===?\s*[\'"]~', $code) === 1) {
            $violations[] = $file->getFilename();
        }
    }

    expect($violations)->toBe([]);
});
