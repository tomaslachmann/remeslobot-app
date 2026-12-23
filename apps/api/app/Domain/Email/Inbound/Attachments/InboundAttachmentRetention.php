<?php

namespace App\Domain\Email\Inbound\Attachments;

use App\Domain\Files\Retention\RetentionClass;

/**
 * Uchování přílohy příchozího e-mailu ({@see InboundAttachments}, #242): drží se se zprávou zákazníka. Dokud se
 * nerozhodne, jak dlouho se drží komunikace, nesmaže se nic.
 *
 * TODO(#296): lhůtu a výmaz příloh rozhodne výmaz komunikace.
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
