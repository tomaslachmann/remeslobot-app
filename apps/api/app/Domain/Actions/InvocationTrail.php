<?php

namespace App\Domain\Actions;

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

    private int $replays = 0;

    /** Zapíše provedený příkaz; `$replayed` = příkaz se neprovedl znovu, vrátil se jeho uložený výsledek. */
    public function record(string $invocationId, bool $replayed): void
    {
        $this->ids[] = $invocationId;
        $this->replays += $replayed ? 1 : 0;
        if (count($this->ids) > self::KEPT) {
            $drop = intdiv(self::KEPT, 2);
            $this->ids = array_slice($this->ids, $drop);
            $this->dropped += $drop;
        }
    }

    /** Kolik uložených výsledků proces dosud vrátil místo provedení; kdo si číslo vezme před prací a po ní, pozná, jestli nějaký dostal. */
    public function replays(): int
    {
        return $this->replays;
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
}
