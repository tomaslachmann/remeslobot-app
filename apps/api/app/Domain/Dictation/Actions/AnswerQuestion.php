<?php

namespace App\Domain\Dictation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Company;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Dictation\Answers\QuestionAnswers;
use App\Domain\Dictation\Corrections\OpenCorrection;
use App\Domain\Dictation\Dictation;
use Carbon\CarbonImmutable;

/**
 * Zapíše odpověď řemeslníka na otázku po domluvení ({@see QuestionAnswers}): blok, otevřené opravy
 * a otázky po odpovědi. Pod zámkem řádku diktátu, takže dvě odpovědi na tentýž diktát se neperou:
 * druhá odpověď na tutéž otázku je `question_not_open`. Na běžící diktát se neodpovídá
 * (`dictation_not_finished`). Pravidla nad hodnotou počítají „v minulosti“ vůči času odpovědi.
 *
 * Třída rizika jako {@see StartDictation}.
 */
final readonly class AnswerQuestion implements Action, CustomerNever, Free, PersonalInput
{
    /**
     * @param  list<string>  $slots  sloty otázky, jak je vrátil stav diktátu
     * @param  array{segment_id: string, from: int, to: int}|null  $correction  úsek opravy otázky; `null` u otázky slotu
     * @param  string|null  $slot  slot, kterého se odpověď týká; `null` u opravy = nic neměnit
     * @param  array<string, mixed>|null  $value  hodnota slotu u otázky slotu
     */
    public function __construct(
        public string $dictationId,
        public array $slots,
        public ?array $correction,
        public ?string $slot,
        public ?array $value,
    ) {}

    public static function personalInput(): array
    {
        return ['slots', 'correction', 'value'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $dictation = Dictation::query()->whereKey($this->dictationId)->lockForUpdate()->firstOrFail();

        if (! $dictation->finished()) {
            throw new Rejection('dictation_not_finished', 'Na otázky se odpovídá až po domluvení.');
        }
        [$block, $corrections, $questions] = app(QuestionAnswers::class)->answer(
            $dictation,
            ['slots' => $this->slots, 'correction' => $this->correction],
            $this->slot,
            $this->value,
            new ValueContext(CarbonImmutable::now(), Company::current()->timezone),
        );
        $dictation->block = $block->toArray();
        $dictation->corrections = array_map(fn (OpenCorrection $correction) => $correction->toArray(), $corrections);
        $dictation->questions = $questions;
        $dictation->save();

        return ['dictation_id' => $dictation->id];
    }
}
