<?php

namespace App\Domain\Crystallization\Slots;

/**
 * Otázka ke slotu: z nejasnosti od modelu, nebo z pravidla nad hodnotou modulu druhu věty.
 * Slot s otázkou je nejasný; po domluvení se z ní stane otázka řemeslníkovi.
 */
final readonly class SlotQuestion
{
    /** @param  list<SlotValue>  $options  možnosti, ze kterých řemeslník vybírá */
    public function __construct(
        public string $slot,
        public string $text,
        public array $options = [],
    ) {}
}
