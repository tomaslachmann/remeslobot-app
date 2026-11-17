<?php

namespace App\Domain\Dictation;

use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Dictation\Preview\TotalsPreview;
use App\Domain\Dictation\Questions\FinalQuestions;
use App\Domain\Dictation\Windows\WindowOutcome;

/**
 * Stav diktátu pro telefon (přes gateway, #108): blok se sloty druhu věty, jestli model další
 * okno zpracuje živě, poslední přijaté `seq`, co se stalo s oknem, po domluvení otázky, návrhy
 * ke schválení z hotového bloku a náhled částek bloku (návrh §3.3).
 */
final readonly class DictationView
{
    /**
     * @param  list<Slot>  $slots  sloty druhu věty bloku
     * @param  list<string>  $rows  `row_id` řádků bloku
     * @param  list<array<string, mixed>>  $questions  otázky po domluvení; prázdné, dokud diktát běží
     * @param  list<string>  $proposalIds  návrhy ke schválení z hotového bloku; prázdné, dokud nevznikly nebo když je blok nemá
     * @param  TotalsPreview|null  $totalsPreview  náhled částek; `null` u druhu věty bez řádků nebo když ho nejde spočítat
     */
    public function __construct(
        public string $id,
        public ?string $sentenceKind,
        public array $rows,
        public array $slots,
        public bool $live,
        public bool $finished,
        public int $lastSeq,
        public ?WindowOutcome $outcome,
        public array $questions,
        public array $proposalIds = [],
        public ?TotalsPreview $totalsPreview = null,
    ) {}

    /**
     * `$live` je živost diktátu pro další okno ({@see DictationLimits::live()}).
     *
     * @param  list<string>  $proposalIds
     */
    public static function of(Dictation $dictation, SentenceKinds $kinds, bool $live, ?WindowOutcome $outcome = null, array $proposalIds = [], ?TotalsPreview $totalsPreview = null): self
    {
        $block = $dictation->block();
        $kind = $block->sentenceKind;

        return new self(
            $dictation->id,
            $kind,
            $block->rows(),
            $kind === null ? [] : $block->slotsOf($kinds->get($kind)->slots()),
            $live,
            $dictation->finished(),
            $dictation->last_seq,
            $outcome,
            array_map(self::question(...), $dictation->questions ?? []),
            $proposalIds,
            $totalsPreview,
        );
    }

    /**
     * Otázka v pořadí polí z {@see FinalQuestions}; `jsonb` pořadí klíčů v objektu nedrží.
     *
     * @param  array<string, mixed>  $question
     * @return array<string, mixed>
     */
    private static function question(array $question): array
    {
        $correction = $question['correction'] ?? null;

        return [
            'slots' => $question['slots'] ?? [],
            'question' => $question['question'] ?? '',
            'options' => $question['options'] ?? [],
            'correction' => is_array($correction) ? ['segment_id' => $correction['segment_id'] ?? '', 'from' => $correction['from'] ?? 0, 'to' => $correction['to'] ?? 0] : null,
        ];
    }
}
