<?php

use Tests\Support\AppProcess;
use Tests\Support\BoundedProcess;

/*
 * Odmítnutí bez `@throws` (v metodě, rozhraní nebo rodiči), schované za `@throws \RuntimeException`
 * nebo v closure či callable, který metoda z vendoru volá později nebo který metoda vrátí, by
 * Scramble nedal do kontraktu (#207). Invokovatelný objekt vrácený pod svým typem chyba není
 * (`ReturnsInvokableRejecter`, #341): `@throws` jeho `__invoke` nese typ; pod `callable` či `mixed`
 * ano (`ReturnsInvokableAsCallable`). PHPStan běží jako v CI,
 * jen s konfigurací kontrolovaných výjimek nad vzorovými třídami: jednou bez Larastanu a jednou
 * s ním (fasády, kolekce).
 */
it('odmítnutí, které se ztratí cestou ke kontroleru, shodí PHPStan', function (string $configuration) {
    $root = dirname(__DIR__, 3);
    // PHPStan je nejpomalejší podproces testů: výchozích 60 s ze Symfony v paralelním běhu pod
    // zátěží občas překročil (#407). Mez je proto BoundedProcess::TIMEOUT, sdílená se všemi
    // podprocesy testů; je konečná a její překročení test shodí s výstupem procesu.
    $process = new BoundedProcess([
        'vendor/bin/phpstan', 'analyse', '--no-progress', '--error-format=json', '--level=0', '--memory-limit=512M',
        "--configuration={$configuration}", 'tests/Fixtures/PHPStan/CheckedThrows',
    ], $root);
    $process->run();

    // Nálezy končí nenulovým kódem, úspěch procesu tedy nic neříká; pád před analýzou pozná až
    // výstup, který není JSON, a zpráva pak ukáže, proč spadl.
    expect(json_validate($process->getOutput()))->toBeTrue(AppProcess::output($process));

    /** @var array{errors: list<string>, files: array<string, array{messages: list<array{message: string, identifier?: string}>}>} $report */
    $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    // Pád během analýzy (třeba na paměti) hlásí PHPStan platným JSONem v `errors`, ne nálezem.
    expect($report['errors'])->toBe([], AppProcess::output($process));
    $errors = collect($report['files'])
        ->flatMap(fn (array $file, string $path) => collect($file['messages'])
            ->map(fn (array $message) => basename($path, '.php').': '.($message['identifier'] ?? $message['message'])))
        ->sort()->values()->all();

    expect($errors)->toBe([
        'RejectsBehindSilentGate: throws.checkedNotInParent',
        'RejectsBehindWideThrows: throws.widerThanChecked',
        'RejectsInDeferredClosure: throws.checkedInDeferredClosure',
        'RejectsInImmediateClosure: missingType.checkedException',
        'RejectsIntoUnknownMethod: throws.checkedInDeferredClosure',
        'RejectsOverSilentBase: throws.checkedNotInParent',
        'RejectsThroughCallableArray: throws.checkedInDeferredClosure',
        'RejectsThroughFacade: throws.checkedInDeferredClosure',
        'RejectsThroughFirstClassCallable: throws.checkedInDeferredClosure',
        'RejectsThroughFirstClassCallable: throws.checkedInDeferredClosure',
        'RejectsThroughFromCallable: throws.checkedInDeferredClosure',
        'RejectsThroughFromCallable: throws.checkedInDeferredClosure',
        'RejectsThroughReturnedClosure: throws.checkedInReturnedClosure',
        'RejectsThroughStoredClosure: throws.checkedInDeferredClosure',
        'RejectsThroughStoredClosure: throws.checkedInDeferredClosure',
        'RejectsWithoutThrows: missingType.checkedException',
        'ReturnsInvokableAsCallable: throws.checkedInReturnedClosure',
        'ReturnsInvokableAsCallable: throws.checkedInReturnedClosure',
    ]);
})->with([
    'bez Larastanu' => 'tests/Support/PHPStan/checked-exceptions.neon',
    's Larastanem' => 'tests/Support/PHPStan/checked-exceptions-larastan.neon',
]);
