<?php

namespace App\Domain\Documents\Types;

use App\Support\Registry\NamedRegistry;

/**
 * Registr typů dokladu: moduly pod tagem `DocumentsServiceProvider::TYPES`.
 * Nový typ (zálohová faktura, daňový doklad k platbě) = nový modul v podsložce a registrace.
 *
 * @extends NamedRegistry<DocumentType>
 */
final class DocumentTypes extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Typ dokladu';
    }

    protected function type(): string
    {
        return DocumentType::class;
    }
}
