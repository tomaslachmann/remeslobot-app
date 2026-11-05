<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence;

use Closure;

/**
 * Verdikty soudce věty v jednom běhu: varianty, které napíšou tutéž větu, se soudí jednou. Žije jen
 * ten běh, další opakování se soudí znovu, jinak by se chyba jednoho verdiktu započítala za všechna.
 */
final class JudgedSentences
{
    /** @var array<string, array{claims: list<array{claim: string, verdict: string, reason: string}>, naturalness: ?int}> */
    private array $judged = [];

    /**
     * @param-immediately-invoked-callable $judge
     *
     * @param  Closure(): array{claims: list<array{claim: string, verdict: string, reason: string}>, naturalness: ?int}  $judge
     * @return array{claims: list<array{claim: string, verdict: string, reason: string}>, naturalness: ?int}
     */
    public function remember(string $key, Closure $judge): array
    {
        return $this->judged[$key] ??= $judge();
    }
}
