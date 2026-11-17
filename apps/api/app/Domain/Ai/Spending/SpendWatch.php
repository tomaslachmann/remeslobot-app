<?php

namespace App\Domain\Ai\Spending;

/**
 * Co se stane, když firmě přibude útrata za model (stropy útraty, návrh §1.6, #1120): oznámení
 * firmě a úsporný režim nad tvrdým stropem. Implementace je mimo port modelu (modul firmy).
 *
 * Volá ho job ve frontě až po zápisu útraty, mimo tah i transakci volajícího: tah zákazníka na
 * něm nikdy nečeká a jeho výjimka tah neshodí. Volání se opakuje po každém placeném volání modelu,
 * proto musí být idempotentní.
 */
interface SpendWatch
{
    /** Firmě `$companyId` přibyla útrata; čte a píše ve vlastním kontextu firmy. */
    public function recorded(string $companyId): void;
}
