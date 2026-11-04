<?php

namespace App\Domain\Dictation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Dictation\Dictation;

/**
 * Ukončí diktát po finálním průchodu: blok, opravy se dvěma sloty z průchodu a otázky po
 * domluvení. Diktát, který už skončil, je `dictation_finished`.
 *
 * Třída rizika jako {@see StartDictation}.
 */
final readonly class FinishDictation implements Action, CustomerNever, Free
{
    /**
     * @param  array{sentence_kind: string|null, rows: list<string>, slots: list<array<string, mixed>>}  $block  blok po finálním průchodu
     * @param  list<list<string>>  $corrections  opravy finálního průchodu, které jmenovaly víc slotů
     * @param  list<array<string, mixed>>  $questions  otázky po domluvení
     */
    public function __construct(
        public string $dictationId,
        public array $block,
        public array $corrections,
        public array $questions,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $dictation = Dictation::query()->whereKey($this->dictationId)->lockForUpdate()->firstOrFail();

        if ($dictation->finished()) {
            throw new Rejection('dictation_finished', 'Diktát už skončil.');
        }

        $dictation->block = $this->block;
        $dictation->corrections = [...$dictation->corrections, ...$this->corrections];
        $dictation->questions = $this->questions;
        $dictation->finished_at = now()->toImmutable();
        $dictation->save();

        return ['dictation_id' => $dictation->id];
    }
}
