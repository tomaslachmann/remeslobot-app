<?php

namespace App\Domain\Proposals\Types\Question;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\Types\PayloadFields;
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

    protected function kind(): string
    {
        return 'Obsah otázky';
    }

    protected function type(): string
    {
        return QuestionContent::class;
    }
}
