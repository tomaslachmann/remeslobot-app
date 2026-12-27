<?php

namespace App\Domain\Rules\Authorization;

/**
 * Co o úkonu říká jeden druh dohod ({@see Judge}): dohoda, která rozhodla, s tím, co říká o provedení
 * ({@see Reason::$says}), a případně informování. Druh mluví o jednom, o druhém, nebo o obojím. K ní další dohody
 * druhu, které se s úkonem potkaly (u dalšího z lidí, na možné zakázce, přebité konkrétnější): rozhodnutí je jmenuje
 * všechny (ADR 0051, scénář 12).
 */
final readonly class Judgement
{
    /** @param  list<Reason>  $others */
    public function __construct(
        public Reason $reason,
        /** Jak se má řemeslník o úkonu dozvědět; `null`, když o tom druh nemluví. */
        public ?Inform $inform = null,
        public array $others = [],
    ) {}
}
