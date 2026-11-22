<?php

namespace Tests\Support\Assistant\Silence;

/** Jeden den simulace ticha (#248): co Hlídač ten den založil a kolik zahájených zpráv odešlo, spočítané z tabulek. */
final readonly class SilenceDay
{
    public function __construct(
        public string $date,
        /** Karty Hlídače: otázky z myslících tahů. */
        public int $cards,
        /** Oznámení řemeslníkovi; do stropu se nepočítají, jen se měří. */
        public int $notices,
        /** Nejvíc zahájených zpráv jedné místnosti, které odešly. */
        public int $maxRoomMessages,
        /** Zahájené zprávy všech místností, které odešly. */
        public int $messages,
    ) {}
}
