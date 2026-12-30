<?php

namespace App\Domain\Evals\Running\JudgmentExport\Conversation;

use App\Domain\Evals\Running\CaseMeasurements;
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

    public function conclude(array $run, array $judgment, JudgeVerdict $verdict): array
    {
        if ($judgment['variant'] === CaseMeasurements::NEEDLESS_QUESTION) {
            $run['details'] = [...$run['details'], ...self::needlessQuestion($verdict)];
        }

        return [...$run, 'failures' => [...$run['failures'], ...$verdict->failures()]];
    }

    /**
     * Zeptala se zbytečně? Neposouzené ani nejisté tvrzení se do měření nepočítá, běh i tak neprojde.
     *
     * @return array<string, bool>
     */
    private static function needlessQuestion(JudgeVerdict $verdict): array
    {
        return match ($verdict->claims[0]['verdict'] ?? null) {
            'holds' => [CaseMeasurements::NEEDLESS_QUESTION => false],
            'fails' => [CaseMeasurements::NEEDLESS_QUESTION => true],
            default => [],
        };
    }
}
