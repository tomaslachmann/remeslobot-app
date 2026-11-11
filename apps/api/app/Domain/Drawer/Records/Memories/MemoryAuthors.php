<?php

namespace App\Domain\Drawer\Records\Memories;

use App\Domain\Actions\Actor;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Memories\Memory;
use App\Domain\Memories\Recall\Recollections;
use Illuminate\Database\Eloquent\Collection;

/**
 * Kdo z firmy Báře paměť řekl, jak to aplikace ukáže pod pamětí (zakladatel 11. 11. 2026: „Ano,
 * jménem“): tomu, kdo čte, „řekl jsi“, u kolegy jeho jméno. Je to stejný autor, jakého si Bára
 * vybaví ({@see Recollections::authors()}); paměť o řemeslníkovi ví Bára přímo od něj. Když se
 * neví, kdo to byl, nebo kolega nemá jméno, aplikace nehádá a autor chybí.
 *
 * Autora dostane jen člen firmy (ten, kdo za něj čte): kdo za žádného člena nejedná, třeba
 * zákazník nebo Hlídač, nedostane nic. Model řádek dostane bez autora ({@see MemoriesRecordKind}).
 */
final class MemoryAuthors
{
    /**
     * ID paměti => autor pro toho, za koho se čte: `you`, když to řekl on sám, jinak `name` kolegy.
     * Paměť bez známého autora v seznamu chybí, a když za žádného člena nečte, chybí všechny.
     * Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * @param  Collection<int, Memory>  $memories
     * @return array<string, array{you: bool, name: string|null}>
     */
    public static function shownTo(Actor $reader, Collection $memories): array
    {
        if (! $reader->actsForUser() || $reader->id === null) {
            return [];
        }
        $authors = Recollections::authors($memories);
        foreach ($memories as $memory) {
            if ($memory->user_id !== null) {
                $authors[$memory->id] = $memory->user_id;
            }
        }
        $readerId = $reader->id;
        $names = TradesmanProfile::accountNames(array_values(array_unique(array_filter($authors, fn (string $author): bool => $author !== $readerId))));

        $shown = [];
        foreach ($authors as $memoryId => $author) {
            if ($author === $readerId) {
                $shown[$memoryId] = ['you' => true, 'name' => null];
            } elseif (isset($names[$author])) {
                $shown[$memoryId] = ['you' => false, 'name' => $names[$author]];
            }
        }

        return $shown;
    }
}
