<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposal;

/** Druh návrhu rozhoduje podle uloženého obsahu, zda ho Bára smí zavřít podle odpovědi v rozhovoru (#616). */
interface ClosableInConversationType extends ProposalType
{
    /** @param array<string, mixed> $payload */
    public function closesInConversation(array $payload): bool;

    /**
     * Odpovědi, které smí Bára za uživatele zapsat podle jeho věty tak, jak by odpověděl na kartě (#1604); `null`, když
     * se návrh větou nevyřizuje. Odpověď, která smí jen ťuknutím na kartě (#1635), tu není.
     *
     * @throws Rejection
     */
    public function sentenceAnswers(Proposal $proposal): ?AnswerOptions;
}
