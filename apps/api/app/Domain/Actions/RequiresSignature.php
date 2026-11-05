<?php

namespace App\Domain\Actions;

/**
 * Akce, která mění částku pro zákazníka nebo nejde vrátit. Bez platného podpisu
 * zařízení se neprovede (ADR 0033, research 04 §2b). Výjimka: parťákovi za uživatele
 * podpis nahradí podepsané povolení oblasti, ale jen u akce, která nese
 * {@see GrantReplacesSignature}; sleva a dobropis podpis vyžadují vždy (ADR 0038, #275).
 */
interface RequiresSignature extends Action
{
    /**
     * Bajty, které zařízení aktéra podepsalo; {@see SignatureVerifier} nad nimi ověří podpis.
     * Akce je skládá jen ze svých dat a aktéra, takže podpis nejde přenést na jinou firmu,
     * jiný záznam ani jiné rozhodnutí. Zpráva musí vázat jednorázový objekt, třeba návrh, který jde
     * rozhodnout jen jednou: idempotenční klíč přehrání nehlídá a nový klíč by se starým podpisem
     * akci provedl znovu. Podpis sám není vlastnost akce: vlastnosti jsou vstup, který se porovnává při
     * opakování, a nový podpis téže opravy platí se stejným klíčem (ADR 0038). Dostane ho
     * `Actions::run` zvlášť a akci ho předá v {@see ActionContext::$signature}.
     */
    public function signedMessage(Actor $actor): string;
}
