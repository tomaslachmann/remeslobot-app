<?php

namespace App\Domain\Evals\Running\JudgmentExport;

use App\Domain\Evals\Running\Conclusion\JudgeVerdict;
use App\Domain\Evals\Running\SuiteReport;
use App\Support\Registry\Named;

/**
 * @phpstan-import-type Judgment from SuiteReport
 * @phpstan-import-type Run from SuiteReport
 */
interface JudgmentKind extends Named
{
    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function evidence(string $companyId, array $context): array;

    /**
     * Zapíše verdikt soudce k položce do běhu reportu: selhání do `failures` a co druh ukazuje v `details`.
     *
     * @param  Run  $run
     * @param  Judgment  $judgment
     * @return Run
     */
    public function conclude(array $run, array $judgment, JudgeVerdict $verdict): array;
}
