<?php

namespace App\Domain\Rooms\Outbound\TemplateAttachments;

use App\Support\Registry\NamedRegistry;

/**
 * Registr příloh e-mailu podle šablony zprávy ({@see TemplateAttachment}).
 *
 * @extends NamedRegistry<TemplateAttachment>
 */
final class TemplateAttachments extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Příloha e-mailu šablony';
    }

    protected function type(): string
    {
        return TemplateAttachment::class;
    }
}
