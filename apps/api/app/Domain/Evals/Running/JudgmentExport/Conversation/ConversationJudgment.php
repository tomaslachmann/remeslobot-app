<?php

namespace App\Domain\Evals\Running\JudgmentExport\Conversation;

use App\Domain\Evals\Kinds\Turn\Outcome\Judge\JudgeCheck;
use App\Domain\Evals\Running\Conclusion\JudgeVerdict;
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

    /** Tvrzení s metrikou ({@see JudgeCheck}) zapíše i její výsledek; nejisté ani neposouzené se do ní nepočítá. */
    public function conclude(array $run, array $judgment, JudgeVerdict $verdict): array
    {
        $result = $verdict->claims[0]['verdict'] ?? null;
        if ($judgment['variant'] !== null && in_array($result, ['holds', 'fails'], true)) {
            $run['metrics'][$judgment['variant']][] = $result === 'holds';
        }

        return [...$run, 'failures' => [...$run['failures'], ...$verdict->failures()]];
    }
}
