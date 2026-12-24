<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Papers;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesAutonomy;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;

/**
 * Úzká oblast: poslání dokumentu (CONTEXT: Dokument) zákazníkovi (#2288). Vlastní oblast, protože zprávy (`messages`) má
 * nová firma povolené a dokument by odešel bez ptaní; zakladatel 23. 12. 2026: „Napřed karta, dohodou lze povolit
 * (Doporučeno)“. Nová firma proto dostane viditelnou dohodu „zeptej se“ (`AutonomyKind::defaults()`). Psaní a úpravy
 * dokumentu do ní nepatří, zákazníkovi z nich nic neodejde.
 */
final readonly class PapersArea implements ConfirmUntilGranted, DescribesAutonomy, TemplateArea
{
    public const string NAME = 'papers';

    public function name(): string
    {
        return self::NAME;
    }

    /** TODO(#746): text bez evalu. */
    public function about(): string
    {
        return 'o dokumentech';
    }

    /** Přesně, co se povolí: jen poslání, ne psaní. TODO(#746): text bez evalu. */
    public function autonomyAbout(): string
    {
        return 'o poslání dokumentů zákazníkovi';
    }

    public function markers(): array
    {
        return [InPapersArea::class];
    }
}
