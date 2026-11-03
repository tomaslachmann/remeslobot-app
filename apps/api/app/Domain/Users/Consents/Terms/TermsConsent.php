<?php

namespace App\Domain\Users\Consents\Terms;

use App\Domain\Users\Consents\Consent;
use App\Domain\Users\LegalDocuments\LegalText;

/**
 * Souhlas s obchodními podmínkami. Políčko je jen pro obchodní podmínky, informace
 * o zpracování údajů je samostatný dokument (rozhodnutí zakladatele v #163: „Jen obchodní
 * podmínky“).
 */
final class TermsConsent implements Consent
{
    public function name(): string
    {
        return 'terms';
    }

    public function current(): LegalText
    {
        return LegalText::of(__DIR__.'/texts', '2026-11-03.1');
    }
}
