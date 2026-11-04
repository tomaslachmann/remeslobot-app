<?php

use App\Domain\Evals\Kinds\Turn\Background\Rounds;

/*
 * Opakování práce na pozadí: kola běží, dokud některé nic neudělá; pojistka proti zacyklení
 * nesmí vyhodit, když práci dokončí poslední povolené kolo.
 */

/**
 * Kolo, které postupně vrátí `$work` a pak už nic.
 *
 * @param  list<int>  $work
 * @return Closure(): int
 */
function roundsDoing(array $work): Closure
{
    return function () use (&$work): int {
        return array_shift($work) ?? 0;
    };
}

it('opakuje kola, dokud některé nic neudělá, a vrátí práci všech kol', function () {
    expect(Rounds::untilIdle(10, roundsDoing([3, 1, 2]), 'Po %d kolech.'))->toBe(6)
        ->and(Rounds::untilIdle(10, roundsDoing([]), 'Po %d kolech.'))->toBe(0);
});

it('poslední povolené kolo smí práci dokončit; chyba je, až když pracuje i kolo po něm', function () {
    expect(Rounds::untilIdle(10, roundsDoing(array_fill(0, 10, 1)), 'Po %d kolech.'))->toBe(10)
        ->and(fn () => Rounds::untilIdle(10, roundsDoing(array_fill(0, 11, 1)), 'Po %d kolech.'))
        ->toThrow(RuntimeException::class, 'Po 10 kolech.');
});
