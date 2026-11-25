<?php

namespace App\Domain\Documents\Files\Retention;

use App\Domain\Files\Retention\RetentionClass;

/**
 * Uchování PDF dokladu (#1452): doklad je po vystavení neměnný a jeho PDF se nemaže. Lhůtu určí účetní.
 *
 * TODO(#487): lhůta uchování dokladů podle účetní.
 */
final class DocumentRetention implements RetentionClass
{
    public const string NAME = 'document';

    public function name(): string
    {
        return self::NAME;
    }

    public function mayDelete(string $fileId): bool
    {
        return false;
    }
}
