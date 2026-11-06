<?php

use Tests\Support\Arch\PhpFiles;

// Peníze nikdy v desetinném čísle (ADR 0039): modul dokladů nezná typ ani funkce, které k němu vedou.
arch('výpočet dokladů nepoužívá zaokrouhlování přes desetinná čísla')
    ->expect('App\Domain\Documents')
    ->not->toUse(['round', 'floor', 'ceil', 'floatval', 'fdiv', 'number_format', 'array_sum']);

test('modul dokladů nemá typ float', function () {
    $violating = array_keys(array_filter(
        PhpFiles::under('app/Domain/Documents'),
        fn (string $code) => preg_match('/\b(float|double)\b/', $code) === 1,
    ));

    expect($violating)->toBe([]);
});

test('modul dokladů nedělí operátorem, výsledek by mohl být desetinné číslo', function () {
    $violating = [];

    foreach (PhpFiles::under('app/Domain/Documents') as $path => $code) {
        foreach (token_get_all($code) as $token) {
            if ($token === '/' || (is_array($token) && $token[0] === T_DIV_EQUAL)) {
                $violating[] = $path;
            }
        }
    }

    expect($violating)->toBe([]);
});
