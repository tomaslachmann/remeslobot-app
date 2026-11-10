<?php

namespace App\Domain\Drawer\Entry;

use App\Domain\Drawer\Sections\Section;

/**
 * Přihrádka na vstupu do šuplíku (návrh 10b): stálé jméno a stálý údaj na dlaždici; `null`
 * u přihrádky, která údaj zatím nemá ({@see Section::count()}).
 */
final readonly class SectionTile
{
    public function __construct(public string $name, public ?int $count) {}
}
