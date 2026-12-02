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
    public function __construct(private ImportGraph $graph) {}

    /**
     * @param  list<string>  $changed  cesty od kořene repa
     * @param  array<string, string>  $lines  změněné řádky podle cesty od kořene repa ({@see ChangedLines})
     * @return list<string>|null testy od `apps/api`; null znamená celou sadu
     */
    public function for(array $changed, array $lines = []): ?array
    {
        $tests = [];
        foreach ($this->byFile($changed, $lines) as ['tests' => $selected]) {
            if ($selected === null) {
                return null;
            }
            array_push($tests, ...$selected);
        }
        $chosen = array_flip($tests);

        return array_values(array_filter($this->graph->integrationTests(), fn (string $test) => isset($chosen[$test])));
    }

    /**
     * Výběr po souborech, aby šel v logu CI auditovat: pravidlo, které soubor pokrylo (krátké jméno třídy, `none`,
     * když žádné), a jeho testy (null znamená celou sadu).
     *
     * @param  list<string>  $changed  cesty od kořene repa
     * @param  array<string, string>  $lines  změněné řádky podle cesty od kořene repa
     * @return array<string, array{rule: string, tests: list<string>|null}>
     */
    public function byFile(array $changed, array $lines = []): array
    {
        $tests = array_flip($this->graph->integrationTests());
        $selection = [];
        foreach ($changed as $path) {
            $rule = array_find(ChangeRules::all(), fn (ChangeRule $rule) => $rule->covers($path));
            $seeds = $rule?->seeds($path, $lines[$path] ?? null, $this->graph);
            $reached = $seeds === null ? null : $this->graph->dependents($seeds);
            $selection[$path] = [
                'rule' => $rule === null ? 'none' : substr((string) strrchr($rule::class, '\\'), 1),
                'tests' => $reached === null ? null : array_values(array_filter($reached, fn (string $file) => isset($tests[$file]))),
            ];
        }

        return $selection;
    }
}
