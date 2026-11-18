<?php

namespace App\Domain\Dictation\Answers;

use App\Domain\Actions\Rejection;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Dictation\Answers\Correction\CorrectionAnswer;
use App\Domain\Dictation\Answers\Slot\SlotAnswer;
use App\Domain\Dictation\Corrections\OpenCorrection;
use App\Domain\Dictation\Corrections\OpenCorrections;
use App\Domain\Dictation\Dictation;
use App\Domain\Dictation\Fills\BlockFills;
use App\Domain\Dictation\Questions\FinalQuestions;
use LogicException;

/**
 * Odpověď řemeslníka na otázku po domluvení (návrh §3.3–3.4; #1149). Otázku najde mezi otázkami
 * diktátu podle `slots` a `correction`, jak je vrátil stav diktátu. Odpověď převede modul druhu
 * otázky ({@see QuestionAnswer}); oprava, které se slot mezitím změnil, o něj přijde
 * ({@see OpenCorrections::after()}), sloty kódu se vyplní znovu ({@see BlockFills}; odpověď mohla
 * změnit, komu) a otázky se složí znovu ze stavu po odpovědi ({@see FinalQuestions}). Jazyku
 * nerozumí: odpověď je volba z nabídky nebo strukturovaná hodnota.
 *
 * @phpstan-import-type Question from QuestionAnswer
 */
final readonly class QuestionAnswers
{
    /** @var list<QuestionAnswer> */
    private array $answers;

    public function __construct(private SentenceKinds $kinds, private FinalQuestions $questions, private BlockFills $fills, SlotAnswer $slot, CorrectionAnswer $correction)
    {
        $this->answers = [$slot, $correction];
    }

    /**
     * Blok, otevřené opravy a otázky diktátu po odpovědi. Diktát je skončený a ve firmě z kontextu.
     *
     * @param  array{slots: list<string>, correction: array{segment_id: string, from: int, to: int}|null}  $asked
     * @param  array<string, mixed>|null  $value
     * @return array{Block, list<OpenCorrection>, list<array<string, mixed>>}
     *
     * @throws Rejection `question_not_open` a odmítnutí modulu otázky
     */
    public function answer(Dictation $dictation, array $asked, ?string $slot, ?array $value, ValueContext $context): array
    {
        $question = self::find($dictation->questions ?? [], $asked) ?? throw new Rejection('question_not_open', 'Tahle otázka už neplatí.');
        $before = $dictation->block();
        $kind = $this->kinds->get($before->sentenceKind ?? throw new LogicException('Diktát s otázkou má druh věty.'));
        $module = array_find($this->answers, fn (QuestionAnswer $answer) => $answer->answers($question)) ?? throw new LogicException('Otázka bez modulu odpovědi.');
        [$block, $corrections] = $module->apply($question, $slot, $value, $before, $dictation->openCorrections(), $kind, $context);
        $corrections = OpenCorrections::after($corrections, [], $before, $block);
        $block = $this->fills->of($dictation->company_id, $block);

        return [$block, $corrections, $this->questions->of($dictation->company_id, $block, $corrections)];
    }

    /**
     * Otázka diktátu se stejnými sloty a úsekem opravy.
     *
     * @param  list<array<string, mixed>>  $questions
     * @param  array{slots: list<string>, correction: array{segment_id: string, from: int, to: int}|null}  $asked
     * @return Question|null
     */
    private static function find(array $questions, array $asked): ?array
    {
        foreach ($questions as $question) {
            /** @var Question $question */
            if ($question['slots'] === $asked['slots'] && self::range($question['correction']) === self::range($asked['correction'])) {
                return $question;
            }
        }

        return null;
    }

    /**
     * Úsek opravy v pevném pořadí polí (`jsonb` pořadí klíčů nedrží).
     *
     * @param  array{segment_id: string, from: int, to: int}|null  $correction
     * @return array{string, int, int}|null
     */
    private static function range(?array $correction): ?array
    {
        return $correction === null ? null : [$correction['segment_id'], $correction['from'], $correction['to']];
    }
}
