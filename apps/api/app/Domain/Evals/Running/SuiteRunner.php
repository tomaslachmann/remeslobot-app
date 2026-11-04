<?php

namespace App\Domain\Evals\Running;

use App\Domain\Ai\Calls\CallMeters;
use App\Domain\Evals\Cases\EvalCase;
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
 * @phpstan-import-type Run from SuiteReport
 */
final readonly class SuiteRunner
{
    public function __construct(private CallMeters $meters) {}

    /**
     * @param  list<EvalCase>  $cases
     */
    public function run(array $cases, int $repeat, CallLedger $ledger): SuiteReport
    {
        return $this->meters->during($ledger, fn () => $this->rounds($cases, $repeat, $ledger));
    }

    /**
     * @param  list<EvalCase>  $cases
     */
    private function rounds(array $cases, int $repeat, CallLedger $ledger): SuiteReport
    {
        /** @var array<string, list<Run>> $runs */
        $runs = array_fill_keys(array_map(fn (EvalCase $case) => $case->id(), $cases), []);
        $costliestRun = 0;

        for ($round = 1; $round <= $repeat; $round++) {
            foreach ($cases as $case) {
                try {
                    $ledger->ensureAffords($costliestRun);
                    $run = $this->once($case, $ledger);
                } catch (BudgetExhausted $e) {
                    return new SuiteReport($cases, $runs, $repeat, $e->getMessage(), $ledger->total());
                }
                $runs[$case->id()][] = $run;
                $costliestRun = max($costliestRun, $run['cost_microusd'] ?? 0);
            }
        }

        return new SuiteReport($cases, $runs, $repeat, null, $ledger->total());
    }

    /**
     * @return Run
     *
     * @throws BudgetExhausted když rozpočet zastavil volání uprostřed běhu
     */
    private function once(EvalCase $case, CallLedger $ledger): array
    {
        $ledger->begin();

        try {
            $result = $case->run($ledger);
        } catch (Throwable $e) {
            $result = new RunResult([self::crash($e)]);

            if (($budget = BudgetExhausted::in($e)) !== null) {
                throw $budget;
            }
        }

        return self::describe($result, $ledger);
    }

    /** Popis pádu běhu (tah nese ve své chybě i selhání modelu). */
    private static function crash(Throwable $e): string
    {
        return 'běh spadl: '.class_basename($e).': '.$e->getMessage();
    }

    /**
     * @return Run
     */
    private static function describe(RunResult $result, CallLedger $ledger): array
    {
        $calls = $ledger->calls();

        return [
            'passed' => $result->passed(),
            'failures' => $result->failures,
            'model_calls' => count($calls),
            'latency_ms' => array_sum(array_map(fn ($call) => $call->latencyMs, $calls)),
            'input_tokens' => array_sum(array_map(fn ($call) => $call->usage()->inputTokens ?? 0, $calls)),
            'output_tokens' => array_sum(array_map(fn ($call) => $call->usage()->outputTokens ?? 0, $calls)),
            'cost_microusd' => $ledger->runCost(),
            'details' => $result->details,
        ];
    }
}
