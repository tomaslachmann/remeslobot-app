<?php

namespace App\Domain\Users\Consents\Terms;

use App\Domain\Users\Consents\Consent;

/** Souhlas s obchodními podmínkami. */
final class TermsConsent implements Consent
{
    public function name(): string
    {
        return 'terms';
    }

    public function version(): string
    {
        // Verze textu; návrh znění je v #163 (rozhodnutí zakladatele v #13), kód se tím nemění.
        return '2026-11';
    }
}
