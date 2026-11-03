<?php

namespace App\Domain\Crystallization\Delta;

/**
 * Položka `opravy` z okna: model dokládá výslovnou opravu jednoho slotu odkazem na finální
 * segment přepisu a rozsahem znaků v něm (`od` včetně, `do` bez). Novou hodnotu nese změna
 * téhož slotu ve stejném okně.
 */
final readonly class SlotCorrection
{
    public function __construct(
        public string $slot,
        public string $segmentId,
        public int $from,
        public int $to,
    ) {}

    /** Táž oprava pod jiným klíčem slotu (jádro přeloží `tmp_id` nového řádku na `row_id`). */
    public function withSlot(string $slot): static
    {
        return new self($slot, $this->segmentId, $this->from, $this->to);
    }
}
