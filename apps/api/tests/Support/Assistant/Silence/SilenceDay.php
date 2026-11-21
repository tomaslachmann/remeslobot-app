<?php

namespace Tests\Support\Assistant\Silence;

/** Jeden den simulace ticha (#248): co Hlídač ten den založil a kolik zahájených zpráv odešlo. */
final readonly class SilenceDay
{
    public function __construct(
        public string $date,
        /** Karty Hlídače do denního stropu (`DailyCards`). */
        public int $cards,
        /** Oznámení řemeslníkovi; do stropu se nepočítají, jen se měří. */
        public int $notices,
        /** Otázky „Poslat i tak“ nad stropem zpráv, které zakládá kód; jen se měří. */
        public int $limitQuestions,
        /** Nejvíc zahájených zpráv jedné místnosti. */
        public int $maxRoomMessages,
        /** Zahájené zprávy všech místností. */
        public int $messages,
    ) {}
}
