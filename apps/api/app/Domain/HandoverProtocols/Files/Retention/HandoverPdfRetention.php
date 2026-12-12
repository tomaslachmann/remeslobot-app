<?php

namespace App\Domain\HandoverProtocols\Files\Retention;

use App\Domain\Files\Retention\RetentionClass;

/**
 * Uchování PDF podepsaného předávacího protokolu (#1952): podepsaný protokol je neměnný a jeho PDF se nemaže,
 * stejně jako PDF vystaveného dokladu.
 */
final class HandoverPdfRetention implements RetentionClass
{
    public const string NAME = 'handover_protocol';

    public function name(): string
    {
        return self::NAME;
    }

    public function mayDelete(string $fileId): bool
    {
        return false;
    }
}
