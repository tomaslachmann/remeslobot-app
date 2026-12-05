<?php

namespace App\Domain\Proposals\Commands;

/**
 * Příkaz, u kterého podpis zařízení závisí na obsahu karty (#1498): třeba údaje firmy chtějí podpis jen při změně
 * IČO nebo plátcovství DPH (zakladatel 25. 11. 2026: „Podpis jen DPH a IČO (Doporučeno)“). Kdo se na podpis ptá,
 * jde přes {@see CommandSignature::required()}; {@see DeferredCommand::requiresSignature()} je u takového příkazu
 * odpověď bez znalosti obsahu.
 */
interface SignsByContent extends DeferredCommand
{
    /**
     * Musí souhlas s tímto vstupem podepsat zařízení? Čte se při vzniku návrhu v kontextu jeho firmy a výsledek se
     * uloží do návrhu (`requires_signature`), takže podpis váže přesně obsah, který karta ukazuje.
     *
     * @param  array<string, mixed>  $input
     */
    public function requiresSignatureFor(array $input): bool;
}
