<?php

namespace App\Domain\Actions;

use Closure;
use Illuminate\Container\Attributes\Singleton;

/**
 * Které příkazy tenhle proces naposledy provedl přes {@see Actions::run()} (ID jejich záznamů, i přehraných a odmítnutých).
 * Kdo potřebuje vědět, co zapsal on sám, si před prací vezme značku ({@see mark()}) a po ní přečte, co přibylo
 * ({@see since()}): volání nástroje tak pozná vlastní události v logu od cizích, i když pod odvozenými klíči provedlo
 * víc akcí (#2373). Drží jen posledních {@see KEPT} ID; práce, která jich provede víc, o nejstarších neví a jejich
 * události pak bere jako cizí (chyba na bezpečnou stranu).
 */
#[Singleton]
final class InvocationTrail
{
    private const int KEPT = 1000;

    /** @var list<string> */
    private array $ids = [];

    /** Kolik ID už z paměti vypadlo; značka je pořadí od startu procesu. */
    private int $dropped = 0;

    public function record(string $invocationId): void
    {
        $this->ids[] = $invocationId;
        if (count($this->ids) > self::KEPT) {
            $drop = intdiv(self::KEPT, 2);
            $this->ids = array_slice($this->ids, $drop);
            $this->dropped += $drop;
        }
    }

    public function mark(): int
    {
        return $this->dropped + count($this->ids);
    }

    /**
     * Příkazy provedené od značky `$mark`, bez opakování.
     *
     * @return list<string>
     */
    public function since(int $mark): array
    {
        return array_values(array_unique(array_slice($this->ids, max(0, $mark - $this->dropped))));
    }

    /**
     * Provede `$work`, které k práci volajícího nepatří: čekání na to, co mezitím udělá někdo jiný (vykonavatel karty).
     * Co během něj proces provedl, se volajícímu nepočítá. V provozu běží ta práce v jiném procesu a nic se nezahodí;
     * v testech ji dělá týž proces.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @param-immediately-invoked-callable $work
     */
    public function apart(Closure $work): mixed
    {
        $mark = $this->mark();
        try {
            return $work();
        } finally {
            array_splice($this->ids, max(0, $mark - $this->dropped));
        }
    }
}
