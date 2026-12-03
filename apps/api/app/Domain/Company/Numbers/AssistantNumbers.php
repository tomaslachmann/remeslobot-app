<?php

namespace App\Domain\Company\Numbers;

/**
 * Číslo parťáka (CONTEXT: Číslo parťáka) a firma, které patří. Podle něj najde příchozí SMS
 * (#241), doručenka (#1034) i hovor (`/calls`, #255) svou firmu a odesílání (#243) číslo odesílatele.
 */
interface AssistantNumbers
{
    /**
     * Firma, které patří číslo parťáka v E.164 nebo v tvaru operátora (`420…` bez `+`,
     * {@see InternationalNumber}); cizí, neznámé nebo neplatné číslo vrátí `null`.
     */
    public function companyFor(string $number): ?string;

    /** Číslo parťáka firmy v E.164; firma bez čísla vrátí `null`. */
    public function numberOf(string $companyId): ?string;
}
