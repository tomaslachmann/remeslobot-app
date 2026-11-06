<?php

namespace App\Domain\Evals\Running\JudgmentExport\ChangeSentence;

use App\Domain\Evals\Running\JudgmentExport\JudgmentKind;
use App\Domain\Evals\Running\JudgmentExport\TurnEvidence;

final readonly class ChangeSentenceJudgment implements JudgmentKind
{
    public function __construct(private TurnEvidence $evidence) {}

    public function name(): string
    {
        return 'change_sentence';
    }

    public function evidence(string $companyId, array $context): array
    {
        return [...$this->evidence->of($companyId), 'sentence_data' => $context];
    }
}
