<?php

namespace App\Domain\Memories\Authors;

use App\Domain\Actions\InvocationAuthors;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Memories\Memory;
use Illuminate\Database\Eloquent\Collection;

/**
 * Kdo z firmy Báře paměť řekl, jak to ví ona sama (zakladatel 10. 11. 2026: „Ano, jménem“) i jak
 * to aplikace ukáže pod pamětí v Šuplíku (zakladatel 11. 11. 2026: „Ano, jménem“). Paměť společnou
 * firmě zná od toho, kdo ji zapsal sám nebo jí ji řekl; paměť o řemeslníkovi ví přímo od něj.
 * Když se neví, kdo to byl, nebo kolega nemá jméno, nehádá.
 *
 * Komu se autor smí říct, rozhoduje volající: vybavování ho před zákazníkem nejmenuje, Šuplík ho
 * dává jen členovi firmy, za kterého se čte.
 */
final class MemoryAuthors
{
    /**
     * ID paměti => autor pro posluchače `$memberId`: `you`, když to Báře řekl on sám, jinak `name`
     * kolegy. Paměť bez známého autora v seznamu chybí. Jména pro všechny paměti naráz jedním
     * dotazem. Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * @param  Collection<int, Memory>  $memories
     * @return array<string, array{you: bool, name: string|null}>
     */
    public static function heardBy(Collection $memories, ?string $memberId): array
    {
        $authors = self::authors($memories);
        $names = TradesmanProfile::accountNames(array_values(array_unique(array_filter($authors, fn (string $author): bool => $author !== $memberId))));

        $heard = [];
        foreach ($authors as $memoryId => $author) {
            if ($author === $memberId) {
                $heard[$memoryId] = ['you' => true, 'name' => null];
            } elseif (isset($names[$author])) {
                $heard[$memoryId] = ['you' => false, 'name' => $names[$author]];
            }
        }

        return $heard;
    }

    /**
     * ID paměti => ID uživatele, od kterého ji Bára ví.
     *
     * @param  Collection<int, Memory>  $memories
     * @return array<string, string>
     */
    private static function authors(Collection $memories): array
    {
        $shared = $memories->filter(fn (Memory $memory): bool => $memory->user_id === null && $memory->invocation_id !== null);
        $invocationAuthors = InvocationAuthors::users(array_values($shared->map(fn (Memory $memory): string => (string) $memory->invocation_id)->all()));

        $authors = [];
        foreach ($memories as $memory) {
            $author = $memory->user_id ?? $invocationAuthors[(string) $memory->invocation_id] ?? null;
            if ($author !== null) {
                $authors[$memory->id] = $author;
            }
        }

        return $authors;
    }
}
