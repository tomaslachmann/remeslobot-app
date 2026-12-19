<?php

namespace App\Domain\Drawer\Sections\Documents;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\Documents\DocumentsRecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Sections\RecordCount;
use App\Domain\Drawer\Sections\Section;

/**
 * Přihrádka Doklady (vize 5.7): faktury a nabídky. Obsah čte aplikace z druhů záznamů `invoices`, `quotes` a pohledu
 * „Vše“ `documents` (#2066); na dlaždici je počet všech vystavených faktur a nabídek. Kdo doklady číst nesmí (finance jen
 * vlastník, hranice registru druhů), dostane dlaždici bez údaje, jako u přihrádky Peníze.
 */
final readonly class DocumentsSection implements Section
{
    public function __construct(private RecordKinds $kinds, private RecordCount $records) {}

    public function name(): string
    {
        return 'documents';
    }

    public function count(Actor $actor): ?int
    {
        if ($this->kinds->refusal(DocumentsRecordKind::NAME, $actor) !== null) {
            return null;
        }

        return $this->records->of(DocumentsRecordKind::NAME, [], $actor);
    }
}
