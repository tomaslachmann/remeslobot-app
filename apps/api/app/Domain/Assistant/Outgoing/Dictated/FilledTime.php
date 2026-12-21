<?php

namespace App\Domain\Assistant\Outgoing\Dictated;

/**
 * Zpráva na pokyn řemeslníka s časem, který do místa doplnil kód (nástroje termínů, #2064, #1597): text tak, jak ho
 * napsal model (`$written`, s místem `$place`), a fráze, kterou kód místo vyplnil, s jejím původem. Kontrola proti jeho
 * slovům tak dostane slova Báry odděleně od času, který složil kód ({@see self::evidence()}), a neposuzuje ho jako
 * slova Báry. Jedna cesta pro zrušení, přesun i nabídku: rozdíl je jen v hodnotě původu.
 */
final readonly class FilledTime
{
    public function __construct(
        public string $written,
        public string $place,
        public string $phrase,
        public TimeOrigin $origin,
    ) {}

    /**
     * Podklad kontroly k místu: místo, fráze a původ.
     *
     * @return array{place: string, phrase: string, origin: string}
     */
    public function evidence(): array
    {
        return ['place' => $this->place, 'phrase' => $this->phrase, 'origin' => $this->origin->value];
    }
}
