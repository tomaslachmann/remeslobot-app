<?php

namespace App\Domain\Dictation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Dictation\Dictation;
use App\Domain\Dictation\Records\SegmentRecord;

/**
 * Ukončí diktát po finálním průchodu: blok, otevřené opravy, otázky po domluvení a co průchod
 * do slotů nedal.
 *
 * Pod zámkem řádku diktátu: diktát, který mezitím skončil (souběžný konec, opakování z gateway),
 * nechá, jak skončil, a nic nezapíše. Když od načtení pro finální průchod přišlo okno nebo segment
 * (zámek diktátu vypršel během volání modelu), nezapíše nic a odmítne `dictation_changed`:
 * finální průchod je neviděl.
 *
 * Třída rizika jako {@see StartDictation}.
 */
final readonly class FinishDictation implements Action, CustomerNever, Free, PersonalInput
{
    /**
     * @param  int  $expectedLastSeq  poslední přijaté `seq`, nad kterým finální průchod běžel
     * @param  int  $expectedSegments  kolik segmentů finální průchod viděl
     * @param  array{sentence_kind: string|null, rows: list<string>, slots: list<array<string, mixed>>}  $block  blok po finálním průchodu
     * @param  list<array<string, mixed>>  $corrections  otevřené opravy po finálním průchodu
     * @param  list<array<string, mixed>>  $questions  otázky po domluvení
     */
    public function __construct(
        public string $dictationId,
        public int $expectedLastSeq,
        public int $expectedSegments,
        public array $block,
        public array $corrections,
        public array $questions,
        public ?string $remainder = null,
    ) {}

    public static function personalInput(): array
    {
        return ['block', 'corrections', 'questions', 'remainder'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $dictation = Dictation::query()->whereKey($this->dictationId)->lockForUpdate()->firstOrFail();

        if ($dictation->finished()) {
            return ['dictation_id' => $dictation->id, 'finished_before' => true];
        }
        if ($dictation->last_seq !== $this->expectedLastSeq || SegmentRecord::query()->where('dictation_id', $dictation->id)->count() !== $this->expectedSegments) {
            throw new Rejection('dictation_changed', 'Diktát se během konce změnil. Pošli konec znovu.');
        }

        $dictation->block = $this->block;
        $dictation->corrections = $this->corrections;
        $dictation->questions = $this->questions;
        $dictation->remainder = $this->remainder;
        $dictation->finished_at = now()->toImmutable();
        $dictation->save();

        return ['dictation_id' => $dictation->id, 'finished_before' => false];
    }
}
