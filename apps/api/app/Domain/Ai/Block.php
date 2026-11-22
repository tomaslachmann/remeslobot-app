<?php

namespace App\Domain\Ai;

use stdClass;

/**
 * Blok obsahu zprávy nebo odpovědi. Kanonický tvar bloku (pro záznam volání, obnovu tahu a eval)
 * skládá {@see Canonical\Codec}; blok dodá jen svá pole. Nový druh bloku = nová třída, řádek
 * v {@see Message::ALLOWED} (seznam čte i kodek) a v překladačích.
 */
interface Block
{
    /**
     * Druh bloku v kanonickém formátu (`kind`).
     */
    public static function kind(): string;

    /**
     * Pole bloku v kanonickém formátu, bez `kind`. Surový JSON jde jako objekt (`stdClass`).
     *
     * @return array<string, mixed>
     */
    public function toCanonical(): array;

    /**
     * @throws \InvalidArgumentException když blok nemá kanonický tvar
     */
    public static function fromCanonical(stdClass $block): static;
}
