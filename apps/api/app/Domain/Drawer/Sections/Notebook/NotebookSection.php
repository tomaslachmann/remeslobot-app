<?php

namespace App\Domain\Drawer\Sections\Notebook;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\Notebook\NotebookRecordKind;
use App\Domain\Drawer\Sections\RecordCount;
use App\Domain\Drawer\Sections\Section;
use App\Domain\Notebook\NotebookEntry;

/**
 * Přihrádka Zápisník (vize 5.7): seznamy věcí, které si řemeslník řekl zapsat ({@see Notebook}, #1584). Na dlaždici je
 * počet otevřených věcí ve všech seznamech; hotové a zrušené se nepočítají.
 */
final readonly class NotebookSection implements Section
{
    public function __construct(private RecordCount $records) {}

    public function name(): string
    {
        return 'notebook';
    }

    public function count(Actor $actor): ?int
    {
        return $this->records->of(NotebookRecordKind::NAME, ['state' => NotebookEntry::OPEN], $actor);
    }
}
