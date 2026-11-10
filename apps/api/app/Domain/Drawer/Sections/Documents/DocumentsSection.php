<?php

namespace App\Domain\Drawer\Sections\Documents;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Sections\Section;

/** Přihrádka Doklady (vize 5.7): faktury a nabídky s pečetí. Obsah čte #292. */
final class DocumentsSection implements Section
{
    public function name(): string
    {
        return 'documents';
    }

    /** TODO(#292): údaj na dlaždici přijde s obsahem přihrádky. */
    public function count(Actor $actor): ?int
    {
        return null;
    }
}
