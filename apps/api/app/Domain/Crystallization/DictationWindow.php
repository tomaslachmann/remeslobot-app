<?php

namespace App\Domain\Crystallization;

use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Transcript\Transcript;

/**
 * Jedno okno diktátu pro stabilizátor: změny slotů, které model v okně vrátil, finální
 * segmenty diktátu, které do té doby viděl, a čas okna s pásmem firmy pro pravidla nad hodnotou.
 * Sestaví ho průchod diktátu (`App\Domain\Dictation`): čas přijetí okna a pásmo firmy do
 * {@see ValueContext}; pořadí oken (`seq`) a zahození zastaralého okna hlídá diktát.
 */
final readonly class DictationWindow
{
    public function __construct(
        public Transcript $transcript,
        public Delta $delta,
        public ValueContext $context,
    ) {}
}
