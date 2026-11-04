<?php

namespace App\Domain\Company\Persona;

/**
 * Šev persony parťáka: jméno a rod parťáka firmy a oslovení řemeslníka. Výchozí implementace je
 * {@see CompanyAssistantPersonas}; volbu jména z předvoleb a rodu v nastavení asistenta
 * přinese #75 a volbu „Vykej“ #303 jinou implementací tohoto portu, volající se nemění.
 */
interface AssistantPersonas
{
    /** Persona parťáka firmy; čte v kontextu firmy (`CompanyContext::run`). */
    public function of(string $companyId): AssistantPersona;
}
