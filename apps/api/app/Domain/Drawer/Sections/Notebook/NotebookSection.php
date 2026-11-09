<?php

namespace App\Domain\Drawer\Sections\Notebook;

use App\Domain\Drawer\Sections\Section;

/** Přihrádka Zápisník (vize 5.7): nákup, úkoly, připomínky a poznámky. Obsah čte #70. */
final class NotebookSection implements Section
{
    public function name(): string
    {
        return 'notebook';
    }
}
