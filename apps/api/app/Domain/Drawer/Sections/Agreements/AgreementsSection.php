<?php

namespace App\Domain\Drawer\Sections\Agreements;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Sections\Section;

/** Přihrádka Dohody (vize 5.7): na čem se řemeslník s parťákem domluvil. Obsah čte #295. */
final class AgreementsSection implements Section
{
    public function name(): string
    {
        return 'agreements';
    }

    /** TODO(#295): údaj na dlaždici přijde s obsahem přihrádky. */
    public function count(Actor $actor): ?int
    {
        return null;
    }
}
