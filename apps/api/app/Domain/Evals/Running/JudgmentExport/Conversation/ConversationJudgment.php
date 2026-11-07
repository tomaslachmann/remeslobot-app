<?php

namespace App\Domain\Evals\Running\JudgmentExport\Conversation;

use App\Domain\Evals\Running\JudgmentExport\JudgmentKind;
use App\Domain\Evals\Running\JudgmentExport\TurnEvidence;

final readonly class ConversationJudgment implements JudgmentKind
{
    public function __construct(private TurnEvidence $evidence) {}

    public function name(): string
    {
        return 'conversation';
    }

    public function evidence(string $companyId, array $context): array
    {
        return [...$this->evidence->of($companyId), ...$context];
    }
}
