<?php

namespace App\Domain\Evals\Running\JudgmentExport;

use App\Support\Registry\Named;

interface JudgmentKind extends Named
{
    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function evidence(string $companyId, array $context): array;
}
