<?php

namespace App\Domain\Email\Inbound\Attachments;

use App\Domain\Files\PersonErasure\FilesErasureStep;
use App\Domain\Files\Retention\RetentionClass;

/**
 * Uchování přílohy příchozího e-mailu ({@see InboundAttachments}, #242): drží se se zprávou zákazníka. Dokud se
 * nerozhodne, jak dlouho se drží komunikace, nesmaže se nic.
 *
 * Výmaz člověka tahle třída nezdrží ({@see FilesErasureStep}; zakladatel 23. 12. 2026: „Ano, výmaz má přednost“).
 * TODO(#296): lhůtu příloh rozhodne výmaz komunikace.
 */
final class InboundAttachmentRetention implements RetentionClass
{
    public const string NAME = 'inbound_email_attachment';

    public function name(): string
    {
        return self::NAME;
    }

    public function mayDelete(string $fileId): bool
    {
        return false;
    }
}
