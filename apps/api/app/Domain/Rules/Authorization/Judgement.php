<?php

namespace App\Domain\Rules\Authorization;

/**
 * Co o úkonu říká jeden druh dohod ({@see Judge}): dohoda, která rozhodla, s tím, co říká o provedení
 * ({@see Reason::$says}), a případně informování. Druh mluví o jednom, o druhém, nebo o obojím.
 */
final readonly class Judgement
{
    public function __construct(
        public Reason $reason,
        /** Jak se má řemeslník o úkonu dozvědět; `null`, když o tom druh nemluví. */
        public ?Inform $inform = null,
    ) {}
}
