<?php

namespace App\Domain\Drawer\Sections\People;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Sections\Section;

/** Přihrádka Lidé (vize 5.7): zákazníci a ostatní lidé kolem firmy. Obsah čte #288. */
final class PeopleSection implements Section
{
    public function name(): string
    {
        return 'people';
    }

    /** TODO(#288): údaj na dlaždici přijde s obsahem přihrádky. */
    public function count(Actor $actor): ?int
    {
        return null;
    }
}
