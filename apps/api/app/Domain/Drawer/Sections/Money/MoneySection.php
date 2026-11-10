<?php

namespace App\Domain\Drawer\Sections\Money;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Sections\Section;

/** Přihrádka Peníze (vize 5.7): kdo dluží a co je zaplaceno. Obsah čte #293. */
final class MoneySection implements Section
{
    public function name(): string
    {
        return 'money';
    }

    /** TODO(#293): údaj na dlaždici přijde s obsahem přihrádky. */
    public function count(Actor $actor): ?int
    {
        return null;
    }
}
