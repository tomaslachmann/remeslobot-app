<?php

namespace App\Domain\Crystallization\Output;

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Discards\DiscardedEntry;

/**
 * Výstup modelu z jednoho okna převedený do doménových typů: změny pro stabilizátor, položky,
 * které zahodil už převod (oprava se dvěma sloty, nový řádek bez `tmp_id`…), a `remainder`,
 * tedy co model z okna do slotů nedal.
 *
 * TODO(#268): `discarded` zapsat do tahu spolu s `WindowResult::$discarded` a po domluvení se
 * zeptat na opravu se dvěma sloty (návrh §3.4); `remainder` předat dál podle #268.
 */
final readonly class WindowOutput
{
    /** @param  list<DiscardedEntry>  $discarded */
    public function __construct(
        public Delta $delta,
        public array $discarded = [],
        public string $remainder = '',
    ) {}
}
