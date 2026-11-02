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
        // Moje rozhodnutí (implementace): znění a verzi textu určí zakladatel.
        return '2026-11';
    }
}
