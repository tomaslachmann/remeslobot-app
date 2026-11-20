<?php

use App\Support\Memo\ScopedMemo;

/*
 * Paměť jednoho běhu (#465, review PR #1251 L3): výpis karet spočítá firmu a hodiny jednou pro všechny karty.
 * Mimo běh se nic nepamatuje, takže hodnota nepřežije požadavek ani job workeru.
 */

it('v běhu spočítá hodnotu pod klíčem jednou', function () {
    $calls = 0;
    $count = function () use (&$calls): int {
        return ++$calls;
    };

    $values = ScopedMemo::run(fn (): array => [ScopedMemo::remember('a', $count), ScopedMemo::remember('a', $count), ScopedMemo::remember('b', $count)]);

    expect($values)->toBe([1, 1, 2])->and($calls)->toBe(2);
});

it('mimo běh počítá pokaždé a po běhu si nic nepamatuje', function () {
    $calls = 0;
    $count = function () use (&$calls): int {
        return ++$calls;
    };

    $outside = [ScopedMemo::remember('a', $count), ScopedMemo::remember('a', $count)];
    ScopedMemo::run(fn (): int => ScopedMemo::remember('a', $count));
    $after = ScopedMemo::remember('a', $count);

    expect($outside)->toBe([1, 2])->and($after)->toBe(4);
});

it('vnořený běh sdílí paměť vnějšího a ten ji po něm drží dál', function () {
    $calls = 0;
    $count = function () use (&$calls): int {
        return ++$calls;
    };

    $values = ScopedMemo::run(function () use ($count): array {
        $first = ScopedMemo::remember('a', $count);
        $inner = ScopedMemo::run(fn (): int => ScopedMemo::remember('a', $count));

        return [$first, $inner, ScopedMemo::remember('a', $count)];
    });

    expect($values)->toBe([1, 1, 1]);
});

it('co poprvé spočítá vnořený běh, má po něm i vnější běh', function () {
    $calls = 0;
    $count = function () use (&$calls): int {
        return ++$calls;
    };

    $values = ScopedMemo::run(function () use ($count): array {
        $inner = ScopedMemo::run(fn (): int => ScopedMemo::remember('a', $count));

        return [$inner, ScopedMemo::remember('a', $count)];
    });

    expect($values)->toBe([1, 1])->and($calls)->toBe(1)
        ->and(ScopedMemo::remember('a', $count))->toBe(2);
});

it('spadlý vnořený běh vnější paměť nezahodí', function () {
    $calls = 0;
    $count = function () use (&$calls): int {
        return ++$calls;
    };

    $after = ScopedMemo::run(function () use ($count): int {
        ScopedMemo::remember('a', $count);
        try {
            ScopedMemo::run(fn (): never => throw new RuntimeException('pád'));
        } catch (RuntimeException) {
        }

        return ScopedMemo::remember('a', $count);
    });

    expect($after)->toBe(1);
});

it('paměť skončí i když běh spadne', function () {
    $calls = 0;
    $count = function () use (&$calls): int {
        return ++$calls;
    };

    expect(fn () => ScopedMemo::run(function () use ($count): never {
        ScopedMemo::remember('a', $count);

        throw new RuntimeException('pád');
    }))->toThrow(RuntimeException::class);

    expect(ScopedMemo::remember('a', $count))->toBe(2);
});
