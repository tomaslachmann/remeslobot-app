<?php

namespace App\Domain\Users\LegalDocuments;

use App\Support\Registry\NamedRegistry;

/**
 * Registr všech právních dokumentů: souhlasy i dokumenty, které souhlasem nejsou (informace
 * o zpracování údajů, krátké texty registrace). Které z nich jsou povinné souhlasy, říká registr `Consents`.
 *
 * @extends NamedRegistry<LegalDocument>
 */
final class LegalDocuments extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Právní dokument';
    }

    protected function type(): string
    {
        return LegalDocument::class;
    }
}
