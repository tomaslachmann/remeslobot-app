<?php

namespace App\Domain\Drawer\Sections\Days;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Sections\Section;

/** Přihrádka Dny (vize 5.7): historie po dnech. Obsah čte #290. */
final class DaysSection implements Section
{
    public function name(): string
    {
        return 'days';
    }

    /** TODO(#290): údaj na dlaždici přijde s obsahem přihrádky. */
    public function count(Actor $actor): ?int
    {
        return null;
    }
}
