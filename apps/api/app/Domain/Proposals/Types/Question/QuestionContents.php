<?php

namespace App\Domain\Proposals\Types\Question;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr obsahů otázky (pod {@see ProposalsServiceProvider::QUESTION_CONTENTS}).
 *
 * @extends NamedRegistry<QuestionContent>
 */
final class QuestionContents extends NamedRegistry
{
    /**
     * Modul obsahu podle diskriminátoru `kind`; neznámý obsah je chyba obsahu `$code`.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws Rejection
     */
    public function of(array $payload, string $code): QuestionContent
    {
        $kind = PayloadFields::text($payload, 'kind', $code);

        return $this->find($kind) ?? throw new Rejection($code, "Neznámý obsah otázky {$kind}.");
    }

    /**
     * Modul obsahu podle diskriminátoru `kind`; obsah, který registr nezná, je `null` (fail-closed).
     *
     * @param  array<string, mixed>  $payload
     */
    public function tryOf(array $payload): ?QuestionContent
    {
        $kind = $payload['kind'] ?? null;

        return is_string($kind) ? $this->find($kind) : null;
    }

    /**
     * Smí Bára otázku s tímto obsahem zavřít podle odpovědi v rozhovoru (#616)? Obsah, který registr
     * nezná, ne (fail-closed).
     *
     * @param  array<string, mixed>  $payload
     */
    public function closesInConversation(array $payload): bool
    {
        return $this->tryOf($payload)?->closesInConversation($payload) === true;
    }

    protected function kind(): string
    {
        return 'Obsah otázky';
    }

    protected function type(): string
    {
        return QuestionContent::class;
    }
}
