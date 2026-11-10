<?php

namespace App\Domain\Drawer\Sections\StepLog;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Sections\Section;

/** Přihrádka Co udělala Bára (vize 5.7): deník kroků parťáka. Obsah čte #291. */
final class StepLogSection implements Section
{
    public function name(): string
    {
        return 'step_log';
    }

    /** TODO(#291): údaj na dlaždici přijde s obsahem přihrádky. */
    public function count(Actor $actor): ?int
    {
        return null;
    }
}
