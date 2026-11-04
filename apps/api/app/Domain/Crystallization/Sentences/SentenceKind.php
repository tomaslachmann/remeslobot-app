<?php

namespace App\Domain\Crystallization\Sentences;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\CrystallizationServiceProvider;
use App\Domain\Crystallization\Schemas\DeltaSchema;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Support\Registry\Named;

/**
 * Modul druhu věty (faktura, položka, termín…; ADR 0042, návrh §3.2). Každý druh je modul
 * v podsložce `Sentences/<Druh>` registrovaný pod {@see CrystallizationServiceProvider::SENTENCE_KINDS}.
 * Jádro krystalizace (router, schémata, převod výstupu, stabilizátor) ho najde v registru
 * {@see SentenceKinds} podle `sentence_kind` z okna a podle druhu se nevětví. Nový druh = nový
 * modul a jeden řádek registrace.
 *
 * Schéma `<Druh>Delta` skládá jádro ({@see DeltaSchema}) ze slotů a druhů hodnot modulu, takže
 * mají všechny druhy vět stejný tvar změn a rozpočet schémat hlídá jeden test.
 *
 * Vlastní případy eval sady jsou v `evals/cases/crystallization/<jméno druhu>/`.
 * TODO(#107): eval sada krystalizace zatím není; případy každého druhu věty přidá #107.
 */
interface SentenceKind extends Named
{
    /** Sloty druhu věty; podle nich jádro přepne blok na tento druh a zahodí cizí sloty. */
    public function slots(): SentenceSlots;

    /**
     * Druhy hodnot (`ValueKinds`), které model smí ve schématu tohoto druhu věty vrátit.
     *
     * @return non-empty-list<string>
     */
    public function valueKinds(): array;

    /**
     * Deterministická pravidla nad strukturovanou hodnotou, nikdy nad textem (čas 0:00–5:59,
     * čas v minulosti, množství ≤ 0): otázka, když hodnota slotu není věrohodná, jinak `null`.
     * „V minulosti“ se počítá vůči času okna v pásmu firmy z `$context`.
     */
    public function questionFor(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion;

    /**
     * Hotový blok jako obsah návrhu ke schválení v pojmech tohoto druhu věty.
     *
     * TODO(#269): návrh z obsahu vznikne jako schválení (#31) s odloženým příkazem druhu věty.
     */
    public function proposal(Block $block): BlockProposal;
}
