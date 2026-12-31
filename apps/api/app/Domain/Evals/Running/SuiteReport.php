<?php

namespace App\Domain\Evals\Running;

use App\Domain\Ai\Calls\Secrets;
use App\Domain\Evals\Running\Conclusion\Conclusion;

/**
 * Výsledek sady s úspěšností po případech a celkem.
 *
 * - `pass_rate` případu: kolik jeho běhů prošlo (odhad pass@1).
 * - `pass_k` případu: prošlo všech `k` = `--repeat` běhů (pass^k, konzistentní úspěch);
 *   `null`, když případ nedoběhl všech `k` běhů (rozpočet) nebo když běh ještě čeká na soudce a
 *   žádný neselhal (`judgments`, ADR 0045). Běh, který čeká na soudce, neprošel: {@see Conclusion}
 *   z něj udělá výsledek až s verdikty, chybějící verdikt je selhání „neposouzeno“ (`not_judged`).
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
 * @phpstan-import-type Measurements from CaseMeasurements
 *
 * @phpstan-type Judgment array{id: string, kind: string, variant: string|null, claims: int}
 * @phpstan-type Run array{run: int, passed: bool, failures: list<string>, model_calls: int, model_call_ids: list<string|null>, latency_ms: int, input_tokens: int, output_tokens: int, cache_read_tokens?: int, cache_write_tokens?: int, cost_microusd: int|null, details: array<string, mixed>, metrics?: array<string, list<bool>>, judgments: list<Judgment>, not_judged: int, reserved?: bool, unsure?: bool}
 * @phpstan-type CaseSummary array{id: string, kind: string, runs: int, passed_runs: int, pass_rate: float|null, pass_k: bool|null, awaiting_judge: int, cost_microusd: int|null, measurements: Measurements, results: list<Run>}
 * @phpstan-type RunCalls array{case: string, run: int, counted: bool, model_calls: list<array<string, mixed>>}
 * @phpstan-type Summary array{cases: int, k: int, cases_pass_k: int, pass_k: float|null, runs: int, passed_runs: int, pass_1: float|null, cost_microusd: int|null, awaiting_judge: int, not_judged: int}
 */
final readonly class SuiteReport
{
    /** @var array<string, list<Run>> */
    private array $runs;

    public ?string $stopped;

    /** @var list<RunCalls> */
    public array $calls;

    /**
     * @param  list<array{id: string, kind: string}>  $cases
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
        return array_map(function (array $case): array {
            $runs = $this->runs[$case['id']] ?? [];
            $passed = count(array_filter($runs, fn (array $run) => $run['passed']));

            return [
                'id' => $case['id'],
                'kind' => $case['kind'],
                'runs' => count($runs),
                'passed_runs' => $passed,
                'pass_rate' => self::ratio($passed, count($runs)),
                'pass_k' => $this->passK($runs),
                'awaiting_judge' => array_sum(array_map(fn (array $run) => count(array_unique(array_column($run['judgments'], 'id'))), $runs)),
                'cost_microusd' => self::total(array_column($runs, 'cost_microusd')),
                'measurements' => CaseMeasurements::of($runs),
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
            'awaiting_judge' => array_sum(array_column($cases, 'awaiting_judge')),
            'not_judged' => array_sum(array_map(fn (array $case) => array_sum(array_column($case['results'], 'not_judged')), $cases)),
        ];
    }

    /**
     * pass^k případu slovy: `nedoběhl`, `čeká na soudce` a `neposouzeno` (selhal jen na chybějícím verdiktu) nejsou výsledek.
     * `s výhradou` říká jen něco navíc o případu, který prošel (`reserved` běhu).
     *
     * @param  CaseSummary  $case
     */
    public function passKText(array $case): string
    {
        return match ($case['pass_k']) {
            true => array_filter(array_column($case['results'], 'reserved')) === [] ? 'ano' : 'ano, s výhradou',
            false => array_filter($case['results'], fn (array $run) => count($run['failures']) > $run['not_judged']) === [] ? 'neposouzeno' : 'ne',
            null => $case['runs'] === $this->repeat ? 'čeká na soudce' : 'nedoběhl',
        };
    }

    public function passed(): bool
    {
        $summary = $this->summary();

        return $this->stopped === null && $summary['cases_pass_k'] === $summary['cases'];
    }

    /** Sada doběhla bez selhání a o výsledku rozhodne až soudce (`evals:conclude`). */
    public function awaitsJudge(): bool
    {
        $cases = $this->cases();

        return $this->stopped === null
            && array_sum(array_column($cases, 'awaiting_judge')) > 0
            && array_filter($cases, fn (array $case) => $case['pass_k'] === false) === [];
    }

    /** Soubor exportu `*.judgments.json` vedle reportu. */
    public static function judgmentsFile(string $report): string
    {
        return substr($report, 0, -strlen('.json')).'.judgments.json';
    }

    /**
     * JSON pro soubory běhu (report, export, závěr).
     *
     * @param  array<string, mixed>  $data
     */
    public static function json(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * @param  list<Run>  $runs
     */
    private function passK(array $runs): ?bool
    {
        return match (true) {
            count($runs) !== $this->repeat => null,
            array_filter($runs, fn (array $run) => $run['failures'] !== []) !== [] => false,
            array_filter($runs, fn (array $run) => $run['judgments'] !== []) !== [] => null,
            default => true,
        };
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
