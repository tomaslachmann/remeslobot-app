<?php

namespace App\Domain\Users\Consents\AiAssistant;

use App\Domain\Users\Consents\Consent;

/** Souhlas „asistent je AI a nic nepošle bez mého souhlasu“. */
final class AiAssistantConsent implements Consent
{
    public function name(): string
    {
        return 'ai_assistant';
    }

    public function version(): string
    {
        // Verze textu; návrh znění je v #163 (rozhodnutí zakladatele v #13), kód se tím nemění.
        return '2026-11';
    }
}
