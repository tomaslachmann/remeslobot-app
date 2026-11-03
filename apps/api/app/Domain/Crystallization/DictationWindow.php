<?php

namespace App\Domain\Crystallization;

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Transcript\Transcript;

/**
 * Jedno okno diktátu pro stabilizátor: změny slotů, které model v okně vrátil, a finální
 * segmenty diktátu, které do té doby viděl.
 *
 * TODO(#268): `seq`, sériové zpracování a zahození zastaralého okna.
 */
final readonly class DictationWindow
{
    public function __construct(public Transcript $transcript, public Delta $delta) {}
}
