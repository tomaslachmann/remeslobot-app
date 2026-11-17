<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Actions\RaiseProposal;

/**
 * Druh návrhu, který obsah při založení doplní z něj samého, ještě před ověřením
 * ({@see RaiseProposal}): u schválení text karty ze vstupu příkazu. Doplněný obsah se uloží
 * a podepisuje se jeho otisk, takže zařízení podepíše to, co řemeslník viděl.
 */
interface CompletesPayload extends ProposalType
{
    /**
     * Obsah s doplněným, co chybí; obsah, který dnešní tvar nepřečte, vrátí beze změny (odmítne ho
     * až ověření). Čte ve firmě z kontextu.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function complete(array $payload): array;
}
