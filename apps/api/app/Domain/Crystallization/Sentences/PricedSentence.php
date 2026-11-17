<?php

namespace App\Domain\Crystallization\Sentences;

/**
 * Schopnost druhu věty: řádky jeho bloku jsou řádky dokladu, takže blok má náhled částek
 * (`Dictation\Preview\Totals`, návrh §3.3, #115). Modul ji zapíná tím, že rozhraní implementuje;
 * kdo náhled čte, se podle jména druhu nevětví. Druh s řádky, které doklad nejsou (položka
 * ceníku), ho nemá.
 */
interface PricedSentence extends SentenceKind {}
