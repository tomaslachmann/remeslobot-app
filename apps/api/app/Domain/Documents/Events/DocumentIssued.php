<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Doklad dostal číslo z řady a pečeť a od té chvíle se nemění. Log nese vazby, typ ({@see BelongsToDocument})
 * a pořadí v řadě roku; obsah dokladu, částky ani strany v něm nejsou. Verze 2 (#1717) nese u dobropisu i fakturu,
 * kterou opravuje (`original_document_id`, jinak `null`): podle ní se pozná, že se zůstatek faktury změnil.
 */
final class DocumentIssued implements ChangesLinkedRecord, Cueing, LinksAggregates
{
    use BelongsToDocument, CuesDocumentJob;

    public function name(): string
    {
        return 'document.issued';
    }

    public function version(): int
    {
        return 2;
    }

    public function payload(): array
    {
        return [...DocumentOwner::fields(), 'doc_type' => Field::code(), 'year' => Field::integer(), 'number' => Field::integer(), 'original_document_id' => Field::id()->nullable()];
    }

    /** Dobropis mění, kolik zbývá na opravované faktuře; vystavením zmizí koncept ze čtení zakázky. */
    public function linkedRecords(): array
    {
        return ['original_document_id', 'job_id'];
    }
}
