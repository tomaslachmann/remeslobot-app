<?php

namespace App\Domain\Evals\Running;

use App\Domain\Ai\Calls\CallMeters;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;
use Throwable;

/**
 * Pustí sadu `$repeat`krát po kolech (v každém kole každý případ jednou), aby při vyčerpaném
 * rozpočtu měl každý případ co nejvíc běhů. Útratu sleduje {@see CallLedger} připojený k portu
 * na celou dobu sady.
 *
 * Před každým během ověří, že se do rozpočtu vejde ještě běh za cenu nejdražšího dosavadního;
 * když ne, nebo když rozpočet zastaví volání uprostřed běhu, sada končí a nedokončený běh se
 * nepočítá do úspěšnosti (jeho útrata v reportu je). Výjimka z běhu (model selhal, tah spadl) je neúspěšný běh, ne konec sady.
 *
 * Volání modelu každého běhu (i neúspěšného a přerušeného rozpočtem) jdou do exportu vedle
 * reportu ({@see SuiteReport::$calls}) s odkazem na případ a opakování.
 *
 * @phpstan-import-type Judgment from SuiteReport
 * @phpstan-import-type Run from SuiteReport
 * @phpstan-import-type RunCalls from SuiteReport
 */
final readonly class SuiteRunner
{
    public function __construct(private CallMeters $meters, private JudgmentExport $judgments) {}

    /**
     * @param  list<EvalCase>  $cases
     *
     * @throws UnsupportedModeSettings
     */
    public function run(array $cases, int $repeat, CallLedger $ledger): SuiteReport
    {
        foreach ($cases as $case) {
            $case->assertSupported();
        }

        return $this->meters->during($ledger, fn () => $this->rounds($cases, $repeat, $ledger));
    }

    /**
     * @param  list<EvalCase>  $cases
     */
    private function rounds(array $cases, int $repeat, CallLedger $ledger): SuiteReport
    {
        /** @var array<string, list<Run>> $runs */
        $runs = array_fill_keys(array_map(fn (EvalCase $case) => $case->id(), $cases), []);
        $described = array_map(fn (EvalCase $case) => ['id' => $case->id(), 'kind' => $case->kind()], $cases);
        /** @var list<RunCalls> $calls */
        $calls = [];
        $costliestRun = 0;

        for ($round = 1; $round <= $repeat; $round++) {
            foreach ($cases as $case) {
                $ledger->begin();

                try {
                    $ledger->ensureAffords($costliestRun);
                    $this->judgments->begin($case->id(), $round);
                    $run = $this->once($case, $round, $ledger);
                } catch (BudgetExhausted $e) {
                    $this->judgments->finish('budget_exhausted');
                    // Přerušený běh se nepočítá, jeho volání ale do exportu patří.
                    if ($ledger->calls() !== []) {
                        $calls[] = self::calls($case, $round, false, $ledger);
                    }

                    return new SuiteReport($described, $runs, $repeat, $e->getMessage(), $ledger->total(), $calls);
                }
                $runs[$case->id()][] = $run;
                $calls[] = self::calls($case, $round, true, $ledger);
                $costliestRun = max($costliestRun, $run['cost_microusd'] ?? 0);
            }
        }

        return new SuiteReport($described, $runs, $repeat, null, $ledger->total(), $calls);
    }

    /**
     * @return Run
     *
     * @throws BudgetExhausted když rozpočet zastavil volání uprostřed běhu
     */
    private function once(EvalCase $case, int $round, CallLedger $ledger): array
    {
        try {
            $result = $case->run($ledger);
        } catch (Throwable $e) {
            $result = new RunResult([self::crash($e)]);

            if (($budget = BudgetExhausted::in($e)) !== null) {
                throw $budget;
            }
            $this->judgments->finish('failed');
        }
        $this->judgments->finish('completed');

        return self::describe($result, $round, $ledger, $this->judgments->judgments());
    }

    /**
     * Záznamy volání běhu pro export s odkazem na případ a opakování.
     *
     * @return RunCalls
     */
    private static function calls(EvalCase $case, int $round, bool $counted, CallLedger $ledger): array
    {
        return ['case' => $case->id(), 'run' => $round, 'counted' => $counted, 'model_calls' => $ledger->records()];
    }

    /** Popis pádu běhu (tah nese ve své chybě i selhání modelu). */
    private static function crash(Throwable $e): string
    {
        return 'běh spadl: '.class_basename($e).': '.$e->getMessage();
    }

    /**
     * Běh, který čeká na soudce, je nerozhodnutý, ne úspěšný (`evals:conclude`).
     *
     * @param  list<Judgment>  $judgments
     * @return Run
     */
    private static function describe(RunResult $result, int $round, CallLedger $ledger, array $judgments): array
    {
        $calls = $ledger->calls();

        return [
            'run' => $round,
            'passed' => $result->passed() && $judgments === [],
            'failures' => $result->failures,
            'model_calls' => count($calls),
            'model_call_ids' => $ledger->recordIds(),
            'latency_ms' => array_sum(array_map(fn ($call) => $call->latencyMs, $calls)),
            'input_tokens' => array_sum(array_map(fn ($call) => $call->usage()->inputTokens ?? 0, $calls)),
            'output_tokens' => array_sum(array_map(fn ($call) => $call->usage()->outputTokens ?? 0, $calls)),
            'cache_read_tokens' => array_sum(array_map(fn ($call) => $call->usage()->cacheReadTokens ?? 0, $calls)),
            'cache_write_tokens' => array_sum(array_map(fn ($call) => ($call->usage()->cacheWriteShortTokens ?? 0) + ($call->usage()->cacheWriteLongTokens ?? 0), $calls)),
            'cost_microusd' => $ledger->runCost(),
            'details' => $result->details,
            'metrics' => $result->metrics,
            'judgments' => $judgments,
            'not_judged' => 0,
        ];
    }
}
