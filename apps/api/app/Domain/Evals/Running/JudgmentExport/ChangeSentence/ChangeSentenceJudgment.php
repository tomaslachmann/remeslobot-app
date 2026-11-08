<?php

namespace App\Domain\Evals\Running\JudgmentExport\ChangeSentence;

use App\Domain\Evals\Running\Conclusion\JudgeVerdict;
use App\Domain\Evals\Running\JudgmentExport\JudgmentKind;
use App\Domain\Evals\Running\JudgmentExport\TurnEvidence;
use RuntimeException;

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

    /**
     * Varianta (`compare: true`, jinak `config`) má selhání s předponou a v `details.variants` verdikty,
     * naturalness a cenu soudce. `outcome.change_sentence` v tahu variantu nemá, jen selhání.
     */
    public function conclude(array $run, array $judgment, JudgeVerdict $verdict): array
    {
        $variant = $judgment['variant'];
        $failures = $variant === null ? $verdict->failures() : array_map(fn (string $failure) => "{$variant}: {$failure}", $verdict->failures());
        /** @var array<string, array<string, mixed>> $variants */
        $variants = $run['details']['variants'] ?? [];
        if ($variant !== null && isset($variants[$variant])) {
            /** @var list<string> $ids */
            $ids = $variants[$variant]['claim_ids'] ?? [];
            /** @var list<string> $known */
            $known = $variants[$variant]['failures'] ?? [];
            $variants[$variant] = [...$variants[$variant],
                'claims' => array_map(fn (array $claim, int $index) => ['id' => $ids[$index] ?? throw new RuntimeException("Varianta {$variant} nemá id tvrzení {$index}."), 'verdict' => $claim['verdict'], 'reason' => $claim['reason']], $verdict->claims, array_keys($verdict->claims)),
                'naturalness' => $verdict->naturalness,
                'failures' => [...$known, ...$verdict->failures()],
                'judge_call' => $verdict->judged() && $verdict->charged ? ['model' => $verdict->model, 'cost_microusd' => $verdict->costMicroUsd] : null,
            ];
            $run['details']['variants'] = $variants;
        }

        return [...$run, 'failures' => [...$run['failures'], ...$failures]];
    }
}
