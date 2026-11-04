<?php

namespace App\Domain\Evals\Running;

use App\Domain\Ai\Calls\Secrets;
use App\Domain\Evals\Cases\EvalCase;

/**
 * Výsledek sady s úspěšností po případech a celkem.
 *
 * - `pass_rate` případu: kolik jeho běhů prošlo (odhad pass@1).
 * - `pass_k` případu: prošlo všech `k` = `--repeat` běhů (pass^k, konzistentní úspěch);
 *   `null`, když případ nedoběhl všech `k` běhů (rozpočet).
 * - `summary.pass_k`: podíl případů s pass^k; `summary.pass_1`: podíl úspěšných běhů.
 *
 * Sada prošla, když doběhla celá a každý případ má pass^k. `spentMicroUsd` je útrata celé sady
 * včetně běhu, který přerušil rozpočet (`summary.cost_microusd` sčítá jen započtené běhy).
 *
 * Volání modelu každého běhu jsou v `calls` (export vedle reportu, `counted: false` = běh, který
 * přerušil rozpočet); běh v reportu na ně odkazuje opakováním (`run`) a id záznamů (`model_call_ids`).
 *
 * Report je jediná cesta do souboru reportu, exportu, na konzoli i do souhrnu v Markdownu, proto
 * tajemství ({@see Secrets}) skryje tady: chyba poskytovatele v selhání běhu může zopakovat klíč.
 *
 * @phpstan-type Run array{run: int, passed: bool, failures: list<string>, model_calls: int, model_call_ids: list<string|null>, latency_ms: int, input_tokens: int, output_tokens: int, cost_microusd: int|null, details: array<string, mixed>}
 * @phpstan-type CaseSummary array{id: string, kind: string, runs: int, passed_runs: int, pass_rate: float|null, pass_k: bool|null, cost_microusd: int|null, results: list<Run>}
 * @phpstan-type RunCalls array{case: string, run: int, counted: bool, model_calls: list<array<string, mixed>>}
 * @phpstan-type Summary array{cases: int, k: int, cases_pass_k: int, pass_k: float|null, runs: int, passed_runs: int, pass_1: float|null, cost_microusd: int|null}
 */
final readonly class SuiteReport
{
    /** @var array<string, list<Run>> */
    private array $runs;

    public ?string $stopped;

    /** @var list<RunCalls> */
    public array $calls;

    /**
     * @param  list<EvalCase>  $cases
     * @param  array<string, list<Run>>  $runs  běhy podle id případu
     * @param  string|null  $stopped  proč sada skončila dřív (rozpočet); `null` = doběhla
     * @param  int|null  $spentMicroUsd  útrata celé sady; `null` = model bez ceníku
     * @param  list<RunCalls>  $calls  volání modelu po bězích, v pořadí běhů
     */
    public function __construct(
        private array $cases,
        array $runs,
        public int $repeat,
        ?string $stopped,
        public ?int $spentMicroUsd,
        array $calls = [],
    ) {
        $this->runs = Secrets::redact($runs);
        $this->stopped = $stopped === null ? null : Secrets::text($stopped);
        $this->calls = Secrets::redact($calls);
    }

    /**
     * Běh, který přerušil rozpočet, s odkazem na jeho volání; `null`, když žádný není.
     *
     * @return array{case: string, run: int, model_call_ids: list<string|null>}|null
     */
    public function interrupted(): ?array
    {
        foreach ($this->calls as $run) {
            if (! $run['counted']) {
                /** @var list<string|null> $ids */
                $ids = array_column($run['model_calls'], 'id');

                return ['case' => $run['case'], 'run' => $run['run'], 'model_call_ids' => $ids];
            }
        }

        return null;
    }

    /**
     * @return list<CaseSummary>
     */
    public function cases(): array
    {
        return array_map(function (EvalCase $case): array {
            $runs = $this->runs[$case->id()] ?? [];
            $passed = count(array_filter($runs, fn (array $run) => $run['passed']));

            return [
                'id' => $case->id(),
                'kind' => $case->kind(),
                'runs' => count($runs),
                'passed_runs' => $passed,
                'pass_rate' => self::ratio($passed, count($runs)),
                'pass_k' => count($runs) === $this->repeat ? $passed === $this->repeat : null,
                'cost_microusd' => self::total(array_column($runs, 'cost_microusd')),
                'results' => $runs,
            ];
        }, $this->cases);
    }

    /**
     * @return Summary
     */
    public function summary(): array
    {
        $cases = $this->cases();
        $passK = count(array_filter($cases, fn (array $case) => $case['pass_k'] === true));
        $runs = array_sum(array_column($cases, 'runs'));
        $passedRuns = array_sum(array_column($cases, 'passed_runs'));

        return [
            'cases' => count($cases),
            'k' => $this->repeat,
            'cases_pass_k' => $passK,
            'pass_k' => self::ratio($passK, count($cases)),
            'runs' => $runs,
            'passed_runs' => $passedRuns,
            'pass_1' => self::ratio($passedRuns, $runs),
            'cost_microusd' => self::total(array_column($cases, 'cost_microusd')),
        ];
    }

    public function passed(): bool
    {
        $summary = $this->summary();

        return $this->stopped === null && $summary['cases_pass_k'] === $summary['cases'];
    }

    private static function ratio(int $part, int $whole): ?float
    {
        return $whole === 0 ? null : round($part / $whole, 3);
    }

    /**
     * @param  list<int|null>  $costs
     */
    private static function total(array $costs): ?int
    {
        return in_array(null, $costs, true) ? null : array_sum($costs);
    }
}
