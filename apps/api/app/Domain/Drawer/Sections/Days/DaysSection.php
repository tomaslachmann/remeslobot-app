<?php

namespace App\Domain\Drawer\Sections\Days;

use App\Domain\Actions\Actor;
use App\Domain\Conversation\Conversation;
use App\Domain\Drawer\Sections\Section;

/**
 * Přihrádka Dny (vize 5.7): historie po dnech. Obsah čte aplikace z výpisu a detailu dne
 * ({@see Days}, #290); na dlaždici je počet dnů, kdy v rozhovoru byla nějaká věc.
 */
final readonly class DaysSection implements Section
{
    public function __construct(private Conversation $conversation) {}

    public function name(): string
    {
        return 'days';
    }

    public function count(Actor $actor): int
    {
        return $this->conversation->foldedCount();
    }
}
