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

    public function item(string $companyId, array $claims, array $text, array $context): array
    {
        /** @var list<array{from: string, channel: string, body: string}> $conversation */
        $conversation = $context['conversation'];

        return [
            'claims' => $claims,
            'text' => array_column(array_filter($conversation, fn (array $entry) => $entry['from'] === 'assistant'), 'body'),
            'evidence' => [...$this->evidence->of($companyId), 'conversation' => $conversation],
        ];
    }
}
