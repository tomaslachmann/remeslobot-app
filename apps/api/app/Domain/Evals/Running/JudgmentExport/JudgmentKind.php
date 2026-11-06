<?php

namespace App\Domain\Evals\Running\JudgmentExport;

use App\Support\Registry\Named;

interface JudgmentKind extends Named
{
    /**
     * @param  list<string>  $claims
     * @param  list<string>  $text
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function item(string $companyId, array $claims, array $text, array $context): array;
}
