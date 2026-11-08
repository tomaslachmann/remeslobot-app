<?php

namespace App\Domain\Evals\Running\Conclusion;

use App\Domain\Evals\Running\JudgmentExport\JudgmentKinds;
use App\Domain\Evals\Running\SuiteReport;

/**
 * Závěr běhu: report z `evals:run` a verdikty soudce (`sol-verdicts.json`). Běhy čekající na soudce
 * dostanou výsledek přes modul svého druhu ({@see JudgmentKinds}), pass^k a úspěšnost pak znovu spočítá
 * {@see SuiteReport}. Běh bez verdiktu neprojde, rozpočet a nedoběhlé běhy zůstávají, jak je zapsal report.
 *
 * @phpstan-import-type Run from SuiteReport
 */
final readonly class Conclusion
{
    public function __construct(private JudgmentKinds $kinds) {}

    /**
     * @param  array<string, mixed>  $document  report z `evals:run`
     */
    public function of(array $document, JudgeVerdicts $verdicts): SuiteReport
    {
        /** @var list<array{id: string, kind: string, results: list<Run>}> $cases */
        $cases = $document['cases'];
        /** @var int $repeat */
        $repeat = $document['repeat'];
        /** @var string|null $stopped */
        $stopped = $document['stopped'];
        /** @var int|null $spent */
        $spent = $document['spent_microusd'];
        $described = array_map(fn (array $case) => ['id' => $case['id'], 'kind' => $case['kind']], $cases);
        $runs = [];
        foreach ($cases as $case) {
            $runs[$case['id']] = array_map(fn (array $run) => $this->concluded($run, $verdicts), $case['results']);
        }

        return new SuiteReport($described, $runs, $repeat, $stopped, $spent);
    }

    /**
     * @param  Run  $run
     * @return Run
     */
    private function concluded(array $run, JudgeVerdicts $verdicts): array
    {
        // Položky s týmž id se počítají a účtují jednou. TODO(#569): export zatím dá každé variantě
        // vlastní id i nad stejnou větou, soudce ji tak posoudí vícekrát; spojí je krok 3.
        $charged = [];
        foreach ($run['judgments'] as $judgment) {
            $verdict = $verdicts->of($judgment['id'], $judgment['claims']);
            $reused = isset($charged[$judgment['id']]);
            $run = $this->kinds->get($judgment['kind'])->conclude($run, $judgment, $reused ? $verdict->reused() : $verdict);
            $run['not_judged'] += $verdict->judged() || $reused ? 0 : 1;
            $charged[$judgment['id']] = true;
        }

        return [...$run, 'judgments' => [], 'passed' => $run['failures'] === []];
    }
}
