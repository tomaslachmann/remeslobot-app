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
        // Moje rozhodnutí (implementace): znění a verzi textu určí zakladatel.
        return '2026-11';
    }
}
