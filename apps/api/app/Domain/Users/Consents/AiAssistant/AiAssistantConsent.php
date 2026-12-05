<?php

namespace App\Domain\Users\Consents\AiAssistant;

use App\Domain\Users\Consents\Consent;
use App\Domain\Users\LegalDocuments\LegalText;

/**
 * Souhlas s pravidly fungování AI asistentky: uživatel bere na vědomí, že parťák je AI, a
 * pověřuje ho jednat za sebe v rozsahu, který nastaví (rozhodnutí zakladatele v #163:
 * „Pověření v nastaveném rozsahu“; ADR 0033). Kroky, které podle pevných hranic služby
 * vyžadují jednotlivé schválení, schvaluje dál řemeslník. Přijetí nemění samostatnost ani
 * kanály (rozhodnutí zakladatele v #163: „Ano, oddělené“). Verze 2026-12-05.1 říká o výchozí samostatnosti termínů
 * (#1791; znění schvaluje zakladatel), dřívější souhlasy platí dál, nové znění se ukáže při další registraci.
 */
final class AiAssistantConsent implements Consent
{
    public function name(): string
    {
        return 'ai_assistant';
    }

    public function current(): LegalText
    {
        return LegalText::of(__DIR__.'/texts', '2026-12-05.1');
    }
}
