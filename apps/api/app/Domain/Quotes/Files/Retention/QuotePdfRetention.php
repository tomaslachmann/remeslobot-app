<?php

namespace App\Domain\Quotes\Files\Retention;

use App\Domain\Files\Retention\RetentionClass;

/**
 * Uchování PDF odeslané verze nabídky (#2008): odeslaná verze je neměnná a její PDF se nemaže, stejně jako PDF
 * vystaveného dokladu a podepsaného předávacího protokolu.
 */
final class QuotePdfRetention implements RetentionClass
{
    public const string NAME = 'quote';

    public function name(): string
    {
        return self::NAME;
    }

    public function mayDelete(string $fileId): bool
    {
        return false;
    }
}
