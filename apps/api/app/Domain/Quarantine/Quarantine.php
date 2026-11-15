<?php

namespace App\Domain\Quarantine;

/**
 * Karanténa (CONTEXT: Karanténa; návrh §5, ADR 0041): zprávu od cizího odesílatele přečte zvlášť,
 * než na ni odpoví tah, a vrátí jen strukturu ({@see Extraction}). Volá ji příjem zprávy pro mail,
 * SMS a sdílení a vzkaz z hovoru (#45); na příjmu nezávisí. V aplikaci ji dělá model
 * ({@see ModelQuarantine}); pevná karanténa bez modelu ({@see FixedQuarantine}) je jen pro testy
 * a zprávy ze seedu eval sady.
 *
 * Nic neztratí ani nevyhodí: když zprávu přečíst nejde, vrátí {@see Extraction::failed()}.
 */
interface Quarantine
{
    /**
     * Přečte `$text`, který přišel zdrojem `$source` (jméno kanálu). Volá se mimo transakci za firmu
     * (`CompanyContext::actingFor()` nebo `run()`): záznam volání a útrata jsou její.
     */
    public function extract(string $text, string $source): Extraction;
}
