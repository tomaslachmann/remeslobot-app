<?php

namespace Tests\Support\Ci\Changes;

use Tests\Support\Ci\ImportGraph;

/**
 * Jeden druh změněného souboru ve výběru testů Integration (#834): od kterých souborů se hledají jejich uživatelé.
 * Cesty změn jsou od kořene repa, výchozí soubory od `apps/api`.
 */
interface ChangeRule
{
    public const string API = 'apps/api/';

    public function covers(string $path): bool;

    /**
     * Soubory, jejichž uživatelé (a ony samy) se testují; null znamená celou sadu.
     *
     * @param  string|null  $lines  změněné řádky souboru, nebo null, když nejsou k dispozici
     * @return list<string>|null
     */
    public function seeds(string $path, ?string $lines, ImportGraph $graph): ?array;
}
