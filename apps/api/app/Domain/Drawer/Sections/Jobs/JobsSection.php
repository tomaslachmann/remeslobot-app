<?php

namespace App\Domain\Drawer\Sections\Jobs;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Sections\RecordCount;
use App\Domain\Drawer\Sections\Section;

/**
 * Přihrádka Zakázky (vize 5.7): rozdělané a hotové zakázky. Obsah čte aplikace z druhu záznamu
 * `jobs` (#912); na dlaždici je počet rozdělaných (zakladatel 10. 11. 2026: „Počet rozdělaných“).
 */
final readonly class JobsSection implements Section
{
    public function __construct(private RecordCount $records) {}

    public function name(): string
    {
        return 'jobs';
    }

    public function count(Actor $actor): int
    {
        return $this->records->of(JobsRecordKind::NAME, [JobsRecordKind::STATE => JobsRecordKind::OPEN], $actor);
    }
}
