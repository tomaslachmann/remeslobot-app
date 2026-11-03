<?php

use Symfony\Component\Process\Process;

/*
 * Odmítnutí bez `@throws` (v metodě, rozhraní nebo rodiči) by Scramble nedal do kontraktu (#207).
 * PHPStan běží jako v CI, jen s konfigurací kontrolovaných výjimek nad vzorovými třídami.
 */
it('odmítnutí, které metoda, rozhraní nebo rodič nedeklaruje v @throws, shodí PHPStan', function () {
    $root = dirname(__DIR__, 3);
    $process = new Process([
        'vendor/bin/phpstan', 'analyse', '--no-progress', '--error-format=json', '--level=0', '--memory-limit=512M',
        '--configuration=tests/Support/PHPStan/checked-exceptions.neon', 'tests/Fixtures/PHPStan/CheckedThrows',
    ], $root);
    $process->run();

    /** @var array{files: array<string, array{messages: list<array{message: string, identifier?: string}>}>} $report */
    $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    $errors = collect($report['files'])
        ->flatMap(fn (array $file, string $path) => collect($file['messages'])
            ->map(fn (array $message) => basename($path, '.php').': '.($message['identifier'] ?? $message['message'])))
        ->sort()->values()->all();

    expect($errors)->toBe([
        'RejectsBehindSilentGate: throws.checkedNotInParent',
        'RejectsOverSilentBase: throws.checkedNotInParent',
        'RejectsWithoutThrows: missingType.checkedException',
    ]);
});
