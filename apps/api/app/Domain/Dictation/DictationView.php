<?php

namespace App\Domain\Dictation;

use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Dictation\Questions\FinalQuestions;
use App\Domain\Dictation\Windows\WindowOutcome;

/**
 * Stav diktátu pro telefon (přes gateway, #108): blok se sloty druhu věty, jestli model další
 * okno zpracuje živě, poslední přijaté `seq`, co se stalo s oknem, po domluvení otázky a návrh
 * ke schválení z hotového bloku.
 */
final readonly class DictationView
{
    /**
     * @param  list<Slot>  $slots  sloty druhu věty bloku
     * @param  list<string>  $rows  `row_id` řádků bloku
     * @param  list<array<string, mixed>>  $questions  otázky po domluvení; prázdné, dokud diktát běží
     * @param  string|null  $proposalId  návrh ke schválení z hotového bloku; `null`, dokud nevznikl nebo když ho blok nemá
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
        public ?string $proposalId = null,
    ) {}

    /** `$live` je živost diktátu pro další okno ({@see DictationLimits::live()}). */
    public static function of(Dictation $dictation, SentenceKinds $kinds, bool $live, ?WindowOutcome $outcome = null, ?string $proposalId = null): self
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
            $proposalId,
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
