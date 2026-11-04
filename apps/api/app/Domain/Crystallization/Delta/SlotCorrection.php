<?php

namespace App\Domain\Crystallization\Delta;

/**
 * Položka `corrections` z okna: model dokládá výslovnou opravu jednoho slotu odkazem na finální
 * segment přepisu a rozsahem znaků v něm (`od` včetně, `do` bez). Novou hodnotu nese změna
 * téhož slotu ve stejném okně.
 */
final readonly class SlotCorrection implements SlotEntry
{
    public function __construct(
        public string $slot,
        public string $segmentId,
        public int $from,
        public int $to,
    ) {}

    public function withSlot(string $slot): static
    {
        return new self($slot, $this->segmentId, $this->from, $this->to);
    }
}
