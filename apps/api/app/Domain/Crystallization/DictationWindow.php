<?php

namespace App\Domain\Crystallization;

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Transcript\Transcript;

/**
 * Jedno okno diktátu pro stabilizátor: změny slotů, které model v okně vrátil, finální
 * segmenty diktátu, které do té doby viděl, a čas okna s pásmem firmy pro pravidla nad hodnotou.
 *
 * TODO(#268): okno sestaví endpoint oken diktátu (čas přijetí okna a pásmo firmy do
 * {@see ValueContext}); `seq`, sériové zpracování a zahození zastaralého okna.
 */
final readonly class DictationWindow
{
    public function __construct(
        public Transcript $transcript,
        public Delta $delta,
        public ValueContext $context,
    ) {}
}
