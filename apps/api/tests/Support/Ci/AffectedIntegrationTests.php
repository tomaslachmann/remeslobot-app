<?php

namespace Tests\Support\Ci;

use Tests\Support\Ci\Changes\ChangeRule;
use Tests\Support\Ci\Changes\ChangeRules;

/**
 * Které testy Integration pustit na PR podle změněných souborů (#834): ty, které změněný kód používají přes
 * libovolně dlouhou cestu odkazů ({@see ImportGraph::dependents()}). Od čeho se hledá, určí pravidlo druhu
 * souboru ({@see ChangeRules}). Celá sada běží na `main`, takže výběr může minout test; co nejde spolehlivě
 * přiřadit, spustí celou sadu.
 */
final readonly class AffectedIntegrationTests
{
    public function __construct(private ImportGraph $graph, private ?CoverageMap $coverage = null) {}

    /**
     * @param  list<string>  $changed  cesty od kořene repa
     * @param  array<string, string>  $lines  změněné řádky podle cesty od kořene repa ({@see ChangedLines})
     * @return list<string>|null testy od `apps/api`; null znamená celou sadu
     */
    public function for(array $changed, array $lines = []): ?array
    {
        $seeds = [];
        foreach ($changed as $path) {
            $rule = array_find(ChangeRules::all($this->coverage), fn (ChangeRule $rule) => $rule->covers($path));
            $found = $rule?->seeds($path, $lines[$path] ?? null, $this->graph);
            if ($found === null) {
                return null;
            }
            array_push($seeds, ...$found);
        }
        $reached = array_flip($this->graph->dependents(array_values(array_unique($seeds))));

        return array_values(array_filter($this->graph->integrationTests(), fn (string $test) => isset($reached[$test])));
    }
}
