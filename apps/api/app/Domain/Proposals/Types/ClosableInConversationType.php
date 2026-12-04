<?php

namespace App\Domain\Proposals\Types;

/** Druh návrhu rozhoduje podle uloženého obsahu, zda ho Bára smí zavřít podle odpovědi v rozhovoru (#616). */
interface ClosableInConversationType extends ProposalType
{
    /** @param array<string, mixed> $payload */
    public function closesInConversation(array $payload): bool;

    /**
     * Smí Bára na návrh s obsahem `$payload` odpovědět za uživatele podle jeho věty tak, jak by odpověděl na kartě (#1604)?
     *
     * @param  array<string, mixed>  $payload
     */
    public function answeredBySentence(array $payload): bool;
}
