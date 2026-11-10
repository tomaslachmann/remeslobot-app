<?php

namespace App\Domain\Drawer\Sections\StepLog;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Sections\Section;

/**
 * Přihrádka Co udělala Bára (vize 5.7): deník kroků parťáka. Obsah čte aplikace z výpisu deníku
 * ({@see StepLog}, #291); na dlaždici je počet kroků, které čtenář v deníku vidí.
 */
final readonly class StepLogSection implements Section
{
    public function __construct(private StepLog $log) {}

    public function name(): string
    {
        return 'step_log';
    }

    public function count(Actor $actor): int
    {
        return $this->log->count();
    }
}
