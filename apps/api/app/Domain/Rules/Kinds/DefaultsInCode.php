<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Rules\Book\RuleBook;

/**
 * Druh, u kterého bez dohody platí výchozí stav držený kódem, ne výchozí věta ({@see RuleKind::fallback()}): okno zpráv
 * (výchozí Po–Pá 8–18) a samostatnost (bez dohody se Bára zeptá). Modul ho řekne z téže definice, podle které kód
 * rozhoduje, takže karta ukončení dohody ({@see RuleBook::after()}, #1616) nemůže slíbit jiný stav, než jaký nastane.
 */
interface DefaultsInCode extends RuleKind
{
    /** Co platí bez dohody, kanonickou větou druhu; `null`, když se Bára bez dohody zeptá. */
    public function withoutAgreement(): ?string;
}
