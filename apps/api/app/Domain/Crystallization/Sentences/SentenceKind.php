<?php

namespace App\Domain\Crystallization\Sentences;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\CrystallizationServiceProvider;
use App\Domain\Crystallization\Schemas\DeltaSchema;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Support\Registry\Named;

/**
 * Modul druhu věty (faktura, položka ceníku, termín…; ADR 0042, návrh §3.2). Každý druh je modul
 * v podsložce `Sentences/<Druh>` registrovaný pod {@see CrystallizationServiceProvider::SENTENCE_KINDS}.
 * Jádro krystalizace (router, schémata, převod výstupu, stabilizátor) ho najde v registru
 * {@see SentenceKinds} podle `sentence_kind` z okna a podle druhu se nevětví. Nový druh = nový
 * modul a jeden řádek registrace.
 *
 * Schéma `<Druh>Delta` skládá jádro ({@see DeltaSchema}) ze slotů modulu a druhů hodnot, které
 * sloty berou, takže mají všechny druhy vět stejný tvar změn a rozpočet schémat hlídá jeden test.
 *
 * Vlastní případy eval sady jsou v `evals/cases/crystallization/<jméno druhu>/`.
 * TODO(#107): eval sada krystalizace zatím není; případy každého druhu věty přidá #107.
 */
interface SentenceKind extends Named
{
    /** Sloty druhu věty a druhy hodnot, které berou. */
    public function slots(): SentenceSlots;

    /**
     * Deterministická pravidla nad strukturovanou hodnotou, nikdy nad textem (čas 0:00–5:59,
     * čas v minulosti, množství ≤ 0…): otázka, když hodnota slotu není věrohodná, jinak `null`.
     * „V minulosti“ se počítá vůči času okna v pásmu firmy z `$context`.
     */
    public function questionFor(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion;

    /**
     * Otázky nad celým blokem po domluvení, které pravidlo nad jednou hodnotou neumí: chybějící
     * údaj, bez kterého druh nemůže dát návrh, nebo vztah dvou slotů (konec před začátkem). Každá
     * je otázka slotu, kterého se týká; prázdný seznam, když blok nic nechybí. Nečte text přepisu;
     * data firmy (ceník u řečené ceny, #1162) čte ve firmě z kontextu.
     *
     * @return list<SlotQuestion>
     */
    public function blockQuestions(Block $block): array;

    /**
     * Hotový blok jako odložené příkazy schválení (#31): co se po souhlasu řemeslníka provede,
     * každý příkaz jako vlastní návrh. Hotový blok nikdy nic neprovede sám (ADR 0042; úzkou výjimku
     * nepotvrzeného podkladu má {@see WritesBeforeProposals}). Prázdný
     * seznam, když druh věty pro tenhle blok příkaz nemá; návrh pak nevznikne. Čte ve firmě
     * z kontextu (ceník, lidé).
     *
     * @return list<BlockProposal>
     */
    public function proposals(Block $block): array;
}
