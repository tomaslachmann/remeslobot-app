<?php

namespace App\Domain\Crystallization\Delta;

use App\Domain\Crystallization\Slots\SlotQuestion;

/**
 * Položky jednoho okna k jednomu slotu. Uvádí-li okno tentýž slot víckrát ve `zmeny`,
 * `opravy` nebo `nejasne`, je to rozpor a stabilizátor slot nezmění.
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
     * @param  list<SlotChange>  $changes  `zmeny` okna, včetně hodnot nových řádků
     * @param  list<SlotCorrection>  $corrections  `opravy`
     * @param  list<SlotQuestion>  $questions  `nejasne`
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

    /** Okno slot zmínilo (`zmeny` nebo `nejasne`), takže v tomto okně neztuhne. */
    public function mentions(): bool
    {
        return $this->change !== null || $this->question !== null;
    }

    /**
     * @template T of SlotChange|SlotCorrection|SlotQuestion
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
