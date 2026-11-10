<?php

namespace App\Domain\Drawer\Sections\Money;

use App\Domain\Drawer\Sections\Section;

/** Přihrádka Peníze (vize 5.7): kdo dluží a co je zaplaceno. Obsah čte #293. */
final class MoneySection implements Section
{
    public function name(): string
    {
        return 'money';
    }
}
