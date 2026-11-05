<?php

namespace App\Domain\Crystallization;

use App\Domain\Crystallization\Delta\AmbiguousCorrection;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Transcript\Transcript;

/**
 * Jedno okno diktátu pro stabilizátor: změny slotů, které model v okně vrátil, finální
 * segmenty diktátu, které do té doby viděl, a čas okna s pásmem firmy pro pravidla nad hodnotou.
 * Sestaví ho průchod diktátu (`App\Domain\Dictation`): čas přijetí okna a pásmo firmy do
 * {@see ValueContext}; pořadí oken (`seq`) a zahození zastaralého okna hlídá diktát. Sloty, které
 * diktát drží mimo ztuhnutí (jmenuje je nevyřešená oprava z dřívějška), stabilizátor nechá kandidáty.
 * Nejasné opravy okna nesou klíče, jak je řekl model; přeloží je stabilizátor.
 */
final readonly class DictationWindow
{
    /**
     * @param  list<string>  $unfrozenSlots  klíče slotů bloku, které v tomto okně neztuhnou
     * @param  list<AmbiguousCorrection>  $ambiguous  nejasné opravy z tohoto okna
     */
    public function __construct(
        public Transcript $transcript,
        public Delta $delta,
        public ValueContext $context,
        public array $unfrozenSlots = [],
        public array $ambiguous = [],
    ) {}
}
