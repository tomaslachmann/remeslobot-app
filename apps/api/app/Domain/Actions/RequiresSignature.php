<?php

namespace App\Domain\Actions;

/**
 * Akce, která mění částku pro zákazníka nebo nejde vrátit. Bez platného podpisu
 * zařízení se neprovede (ADR 0033, research 04 §2b).
 */
interface RequiresSignature extends Action
{
    /**
     * Bajty, které zařízení aktéra podepsalo; {@see SignatureVerifier} nad nimi ověří podpis.
     * Akce je skládá jen ze svých dat a aktéra, takže podpis nejde přenést na jinou firmu,
     * jiný záznam ani jiné rozhodnutí.
     */
    public function signedMessage(Actor $actor): string;
}
