<?php

namespace App\Domain\Company\Numbers\Configured;

use App\Domain\Company\Numbers\AssistantNumbers;
use App\Domain\Company\Numbers\InternationalNumber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Do zprovoznění funkcionality jedno číslo parťáka z konfigurace (`vonage.assistant_number`,
 * rozhodnutí zakladatele 12. 11. 2026). Bez čísla nebo bez firmy nepatří nic nikomu.
 * Číslo se porovnává po normalizaci {@see InternationalNumber}, takže projde E.164 i tvar
 * operátora (`420…` bez `+`). Neplatné číslo nebo ID firmy v konfiguraci se nahlásí do logu
 * nejvýš jednou za hodinu (vzor `SmsDailyCap::alert`) a číslo pak nepatří nikomu.
 *
 * TODO(#17): nákup a přidělování čísel firmám přes API nahradí tuhle implementaci.
 */
final class ConfiguredAssistantNumbers implements AssistantNumbers
{
    private const int ALERT_SECONDS = 3600;

    public function companyFor(string $number): ?string
    {
        $configured = self::configured();

        return $configured !== null && InternationalNumber::e164($number) === $configured['number'] ? $configured['company'] : null;
    }

    public function numberOf(string $companyId): ?string
    {
        $configured = self::configured();

        return $configured !== null && strtolower($companyId) === $configured['company'] ? $configured['number'] : null;
    }

    /** @return array{number: string, company: string}|null číslo v E.164 a ID firmy malými písmeny */
    private static function configured(): ?array
    {
        $number = config('vonage.assistant_number.number');
        $company = config('vonage.assistant_number.company_id');
        if (! is_string($number) || $number === '' || ! is_string($company) || $company === '') {
            return null;
        }
        $e164 = InternationalNumber::e164($number);
        if ($e164 === null || ! Str::isUuid($company)) {
            if (Cache::add('vonage-assistant-number-alert', true, self::ALERT_SECONDS)) {
                Log::critical('VONAGE_ASSISTANT_NUMBER nebo VONAGE_ASSISTANT_NUMBER_COMPANY_ID není platné číslo či UUID: číslo parťáka nepatří žádné firmě.');
            }

            return null;
        }

        return ['number' => $e164, 'company' => strtolower($company)];
    }
}
