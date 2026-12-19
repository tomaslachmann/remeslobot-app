<?php

namespace App\Domain\Drawer\Entry;

use App\Domain\Drawer\Sections\Section;
use App\Domain\Drawer\Sections\TiledSection;

/**
 * Přihrádka na vstupu do šuplíku (návrh 10b): stálé jméno a stálý údaj na dlaždici; `null`
 * u přihrádky, která údaj zatím nemá ({@see Section::count()}). Přihrádka s víc údaji na dlaždici (Peníze: dlužná
 * částka a počet po splatnosti) je nese pojmenované v `figures` ({@see TiledSection}); ostatní mají `figures` prázdné.
 */
final readonly class SectionTile
{
    /** @param  array<string, int>  $figures  údaj na dlaždici navíc: jméno => hodnota */
    public function __construct(public string $name, public ?int $count, public array $figures = []) {}
}
