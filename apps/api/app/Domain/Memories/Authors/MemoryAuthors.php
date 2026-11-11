<?php

namespace App\Domain\Memories\Authors;

use App\Domain\Actions\InvocationAuthors;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Memories\Memory;
use App\Domain\Users\Gender\AccountGender;
use Illuminate\Database\Eloquent\Collection;

/**
 * Kdo z firmy Báře paměť řekl, jak to ví ona sama (zakladatel 10. 11. 2026: „Ano, jménem“) i jak
 * to aplikace ukáže pod pamětí v Šuplíku (zakladatel 11. 11. 2026: „Ano, jménem“). Paměť společnou
 * firmě zná od toho, kdo ji zapsal sám nebo jí ji řekl; paměť o řemeslníkovi ví přímo od něj.
 * Když se neví, kdo to byl, nebo kolega nemá jméno, nehádá. Rod autora jde s ním, aby aplikace
 * řekla „řekla“ (zakladatel 11. 11. 2026, #992); účet bez rodu má `null` a mluví se o něm jako dosud.
 *
 * Komu se autor smí říct, rozhoduje volající: vybavování ho před zákazníkem nejmenuje, Šuplík ho
 * dává jen členovi firmy, za kterého se čte.
 */
final class MemoryAuthors
{
    /**
     * ID paměti => autor pro posluchače `$memberId`: `you`, když to Báře řekl on sám, jinak `name`
     * kolegy, a `gender` autora. Paměť bez známého autora v seznamu chybí. Jména i rody pro všechny
     * paměti naráz, každé jedním dotazem. Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * @param  Collection<int, Memory>  $memories
     * @return array<string, array{you: bool, name: string|null, gender: AccountGender|null}>
     */
    public static function heardBy(Collection $memories, ?string $memberId): array
    {
        $authors = self::authors($memories);
        $users = array_values(array_unique($authors));
        $names = TradesmanProfile::accountNames(array_values(array_filter($users, fn (string $author): bool => $author !== $memberId)));
        $genders = TradesmanProfile::accountGenders($users);

        $heard = [];
        foreach ($authors as $memoryId => $author) {
            if ($author === $memberId) {
                $heard[$memoryId] = ['you' => true, 'name' => null, 'gender' => $genders[$author] ?? null];
            } elseif (isset($names[$author])) {
                $heard[$memoryId] = ['you' => false, 'name' => $names[$author], 'gender' => $genders[$author] ?? null];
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
