<?php

namespace App\Domain\Crystallization\Sentences;

use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Support\Registry\Named;

/**
 * Modul druhu věty (faktura, položka, termín…; ADR 0042). Jádro krystalizace ho najde
 * v registru {@see SentenceKinds} podle `veta` z okna a podle druhu se nevětví.
 *
 * TODO(#267): schéma `<Veta>Delta`, převod hotového bloku na návrh a případy eval sady;
 * pilotní moduly `Invoice`, `Item` a `Appointment`.
 */
interface SentenceKind extends Named
{
    /**
     * Deterministická pravidla nad strukturovanou hodnotou, nikdy nad textem (čas 0:00–5:59,
     * čas v minulosti, množství ≤ 0): otázka, když hodnota slotu není věrohodná, jinak `null`.
     * „V minulosti“ se počítá vůči času okna v pásmu firmy z `$context`.
     */
    public function questionFor(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion;
}
