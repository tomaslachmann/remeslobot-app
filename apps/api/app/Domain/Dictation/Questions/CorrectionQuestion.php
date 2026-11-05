<?php

namespace App\Domain\Dictation\Questions;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Dictation\Corrections\OpenCorrection;

/**
 * Otázka na otevřenou opravu ({@see OpenCorrection}) po domluvení: sloveso v rodu persony,
 * citace řečeného úseku a jména slotů ({@see SlotNames}) jako volba; možnosti jsou jmenované
 * sloty aktuálního druhu věty s navrženou hodnotou. Zbude-li jediný slot, volba se nenabízí:
 * otázka se zeptá, jestli ho změnit, a navržená hodnota zůstane u opravy (#269). Rozsah mimo
 * segment se necituje, řemeslník ale o opravu nepřijde.
 */
final readonly class CorrectionQuestion
{
    /** S citací a volbou (zakladatel 4. 11. 2026). */
    public const string CHOICE = '%s jsem „%s“, ale nevím, čeho se to týká. Mám změnit %s?';

    /** Bez citace (rozsah mimo segment) s volbou. */
    public const string CHOICE_UNQUOTED = '%s jsem opravu, ale nevím, čeho se týká. Mám změnit %s?';

    /** S citací a jediným slotem druhu věty. */
    public const string SINGLE = '%s jsem „%s“. Mám podle toho změnit %s?';

    /** Bez citace s jediným slotem druhu věty. */
    public const string SINGLE_UNQUOTED = '%s jsem opravu. Mám podle ní změnit %s?';

    /** Spojka poslední možnosti volby: „komu, nebo k čemu“, „komu, kdy, nebo k čemu“. */
    public const string OR = ', nebo ';

    public function __construct(private SlotNames $names) {}

    /**
     * Otázka; `null`, když žádný jmenovaný slot aktuální druh věty nemá. `correction` je úsek
     * opravy: odliší otázku od otázky slotu a spáruje ji s `dictations.corrections` (#269).
     *
     * @return array{slots: list<string>, question: string, options: list<array{slot: string, value: array<string, mixed>|null}>, correction: array{segment_id: string, from: int, to: int}}|null
     */
    public function of(string $heard, OpenCorrection $correction, SentenceSlots $slots, Block $block): ?array
    {
        $held = array_values(array_filter($correction->options, fn (array $option) => $slots->holds($option['slot'])));

        if ($held === []) {
            return null;
        }
        $names = $this->names->of($slots, $block, array_column($held, 'slot'));
        $single = count($held) === 1;
        $text = $correction->quote === null
            ? sprintf($single ? self::SINGLE_UNQUOTED : self::CHOICE_UNQUOTED, $heard, self::choice($names))
            : sprintf($single ? self::SINGLE : self::CHOICE, $heard, $correction->quote, self::choice($names));

        return [
            'slots' => array_column($held, 'slot'),
            'question' => $text,
            'options' => $single ? [] : $held,
            'correction' => ['segment_id' => $correction->segmentId, 'from' => $correction->from, 'to' => $correction->to],
        ];
    }

    /** @param  non-empty-list<string>  $names */
    private static function choice(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? $last : implode(', ', $names).self::OR.$last;
    }
}
