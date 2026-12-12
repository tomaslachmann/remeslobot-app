<?php

namespace App\Domain\HandoverProtocols\Signing;

use App\Domain\Files\Retention\RetentionClass;

/**
 * Uchování souboru s podpisem zákazníka na předávacím protokolu (#1951): podepsaný protokol je neměnný a podpis
 * se s ním nemaže. Lhůtu určí účetní jako u dokladů.
 *
 * TODO(#487): lhůta uchování podle účetní.
 */
final class HandoverSignatureRetention implements RetentionClass
{
    public const string NAME = 'handover_signature';

    public function name(): string
    {
        return self::NAME;
    }

    public function mayDelete(string $fileId): bool
    {
        return false;
    }
}
