<?php

namespace App\Domain\Drawer\Sections\People;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Sections\RecordCount;
use App\Domain\Drawer\Sections\Section;

/**
 * Přihrádka Lidé (vize 5.7): zákazníci a ostatní lidé kolem firmy. Obsah čte aplikace z druhu
 * záznamu `people` (#288); na dlaždici je počet všech lidí („24 lidí“, návrh 10b).
 */
final readonly class PeopleSection implements Section
{
    public function __construct(private RecordCount $records) {}

    public function name(): string
    {
        return 'people';
    }

    public function count(Actor $actor): int
    {
        return $this->records->of(PeopleRecordKind::NAME, [], $actor);
    }
}
