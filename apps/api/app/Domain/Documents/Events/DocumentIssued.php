<?php

namespace App\Domain\Documents\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\LinksAggregates;
use App\Domain\Events\Schema\Field;

/**
 * Doklad dostal číslo z řady a pečeť a od té chvíle se nemění. Log nese vazby, typ ({@see BelongsToDocument})
 * a pořadí v řadě roku; obsah dokladu, částky ani strany v něm nejsou.
 */
final class DocumentIssued implements Cueing, LinksAggregates
{
    use BelongsToDocument, CuesDocumentJob;

    public function name(): string
    {
        return 'document.issued';
    }

    public function payload(): array
    {
        return [...DocumentOwner::fields(), 'doc_type' => Field::code(), 'year' => Field::integer(), 'number' => Field::integer()];
    }
}
