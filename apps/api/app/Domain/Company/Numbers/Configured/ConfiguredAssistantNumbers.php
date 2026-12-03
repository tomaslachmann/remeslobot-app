<?php

namespace App\Domain\Company\Numbers\Configured;

use App\Domain\Company\Numbers\AssistantNumbers;

/**
 * Do zprovoznění funkcionality jedno číslo parťáka z konfigurace (`vonage.assistant_number`,
 * rozhodnutí zakladatele 12. 11. 2026). Bez čísla nebo bez firmy nepatří nic nikomu.
 * Čísla se porovnávají přesně v E.164; převod z formátu Vonage (bez `+`) dělá volající.
 *
 * TODO(#17): nákup a přidělování čísel firmám přes API nahradí tuhle implementaci.
 */
final class ConfiguredAssistantNumbers implements AssistantNumbers
{
    public function companyFor(string $e164): ?string
    {
        [$number, $companyId] = self::configured();

        return $number !== null && $companyId !== null && $number === $e164 ? $companyId : null;
    }

    public function numberOf(string $companyId): ?string
    {
        [$number, $configuredCompany] = self::configured();

        return $number !== null && $configuredCompany !== null && $configuredCompany === $companyId ? $number : null;
    }

    /** @return array{?string, ?string} číslo a firma, prázdné hodnoty jako `null` */
    private static function configured(): array
    {
        $number = config('vonage.assistant_number.number');
        $companyId = config('vonage.assistant_number.company_id');

        return [
            is_string($number) && $number !== '' ? $number : null,
            is_string($companyId) && $companyId !== '' ? $companyId : null,
        ];
    }
}
