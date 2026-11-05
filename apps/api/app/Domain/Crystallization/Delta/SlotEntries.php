<?php

namespace App\Domain\Crystallization\Delta;

use App\Domain\Crystallization\Slots\SlotQuestion;

/**
 * Položky jednoho okna k jednomu slotu. Uvádí-li okno tentýž slot víckrát ve `changes`,
 * `corrections` nebo `questions`, je to rozpor a stabilizátor slot nezmění.
 */
final readonly class SlotEntries
{
    private function __construct(
        public ?SlotChange $change,
        public ?SlotCorrection $correction,
        public ?SlotQuestion $question,
        public bool $conflicting,
    ) {}

    /**
     * @param  list<SlotChange>  $changes  `changes` okna, včetně hodnot nových řádků
     * @param  list<SlotCorrection>  $corrections  `corrections`
     * @param  list<SlotQuestion>  $questions  `questions`
     * @return array<string, self> podle klíče slotu, v pořadí prvního výskytu
     */
    public static function of(array $changes, array $corrections, array $questions): array
    {
        $bySlot = [
            'changes' => self::bySlot($changes),
            'corrections' => self::bySlot($corrections),
            'questions' => self::bySlot($questions),
        ];
        $entries = [];

        foreach (array_keys($bySlot['changes'] + $bySlot['corrections'] + $bySlot['questions']) as $slot) {
            $slot = (string) $slot;
            $changesOf = $bySlot['changes'][$slot] ?? [];
            $correctionsOf = $bySlot['corrections'][$slot] ?? [];
            $questionsOf = $bySlot['questions'][$slot] ?? [];

            $entries[$slot] = new self(
                $changesOf[0] ?? null,
                $correctionsOf[0] ?? null,
                $questionsOf[0] ?? null,
                max(count($changesOf), count($correctionsOf), count($questionsOf)) > 1,
            );
        }

        return $entries;
    }

    /**
     * Sloty, které okno uvádí víckrát: rozpor má přednost, takže druh ani platnost jejich
     * hodnot se nekontroluje a slot zůstane beze změny s `conflicting_entries`.
     *
     * @param  list<string>  $slots  klíče slotů položek jednoho seznamu okna
     * @return array<string, true>
     */
    public static function repeated(array $slots): array
    {
        return array_fill_keys(array_map(strval(...), array_keys(array_filter(array_count_values($slots), fn (int $count) => $count > 1))), true);
    }

    /** Tytéž položky bez změny slotu. */
    public function withoutChange(): self
    {
        return new self(null, $this->correction, $this->question, $this->conflicting);
    }

    /** Okno slot zmínilo (`changes` nebo `questions`), takže v tomto okně neztuhne. */
    public function mentions(): bool
    {
        return $this->change !== null || $this->question !== null;
    }

    /**
     * @template T of SlotEntry
     *
     * @param  list<T>  $entries
     * @return array<string, non-empty-list<T>>
     */
    private static function bySlot(array $entries): array
    {
        $grouped = [];

        foreach ($entries as $entry) {
            $grouped[$entry->slot][] = $entry;
        }

        return $grouped;
    }
}
