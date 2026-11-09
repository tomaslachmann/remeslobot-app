<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Check\ClaimCheck;

/**
 * Společný základ tvrzení o tom, co řekl řemeslník a tenhle tah to má předat (#731, #830). Co v jeho slovech
 * je, posoudí kontrolní volání proti faktu {@see ClaimCheck::TRADESMAN_WORDS}; mimo navazující tah opora
 * neplatí (hlídá `ReplyDraft`). Modul říká jen jméno, popis pro model a třídu rizika, kterou nese.
 */
abstract readonly class RelayedWordsClaim implements ClaimKind
{
    /** Kdy Bára tvrzení dá; dostane to model v popisu druhu. */
    abstract protected function description(): string;

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [$this->name()], 'description' => $this->description()],
        ]);
    }

    public function support(array $claim, ScriptContent $script): array
    {
        return ['rests_on' => ClaimCheck::TRADESMAN_WORDS];
    }

    /** Fráze nemá: částku ani čas tu nezná kód, řekl je řemeslník a Bára je předá slovy. */
    public function phrase(array $claim, ScriptContent $script): ?string
    {
        return null;
    }

    public function riskType(): string
    {
        return static::class;
    }

    /** Mimo navazující tah je to omyl modelu: dostane další pokus a odpoví bez tvrzení. */
    public function endsTurnWithoutSupport(): bool
    {
        return false;
    }
}
