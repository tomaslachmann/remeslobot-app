<?php

namespace App\Domain\Drawer\Sections\Documents;

use App\Domain\Drawer\Sections\Section;

/** Přihrádka Doklady (vize 5.7): faktury a nabídky s pečetí. Obsah čte #292. */
final class DocumentsSection implements Section
{
    public function name(): string
    {
        return 'documents';
    }
}
