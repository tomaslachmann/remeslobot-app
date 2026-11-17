<?php

namespace App\Domain\Dictation\Answers\Slot;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\SchemaValidator;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\ValueKinds;
use App\Domain\Dictation\Answers\AnsweredSlot;
use App\Domain\Dictation\Answers\QuestionAnswer;

/**
 * Odpověď na otázku nejasného slotu: hodnota slotu. Otázka s možnostmi bere jen jednu z nich
 * (hodnotu vezme z otázky, ne od klienta); otázka bez možností bere strukturovanou hodnotu druhu,
 * který slot bere, ověřenou schématem druhu hodnoty jako výstup modelu. Odkaz na člověka nebo
 * položku ceníku bez možností neprojde: id z kontextu firmy nabízí jen otázka.
 *
 * @phpstan-import-type Question from QuestionAnswer
 */
final readonly class SlotAnswer implements QuestionAnswer
{
    public function __construct(private ValueKinds $values) {}

    public function answers(array $question): bool
    {
        return $question['correction'] === null;
    }

    public function apply(array $question, ?string $slot, ?array $value, Block $block, array $corrections, SentenceKind $kind, ValueContext $context): array
    {
        $key = $question['slots'][0];

        if ($slot !== $key || $value === null) {
            throw new Rejection('invalid_answer', 'Na tuhle otázku odpověz hodnotou jejího slotu.');
        }
        $current = $block->slot($key);
        $offered = $question['options'] !== [];
        $answer = $offered ? self::offered($question['options'], $value) : $this->free($key, $value, $kind);
        $next = AnsweredSlot::settle($current->changed($answer), $kind, $context, $offered ? $current->question : null);

        return [$block->with($next), $corrections];
    }

    /**
     * Možnost otázky, kterou odpověď vybrala; porovnání bez ohledu na pořadí klíčů.
     *
     * @param  list<array<string, mixed>>  $options
     * @param  array<string, mixed>  $value
     *
     * @throws Rejection
     */
    private static function offered(array $options, array $value): SlotValue
    {
        foreach ($options as $option) {
            if (self::same($option, $value)) {
                return new SlotValue($option);
            }
        }

        throw new Rejection('answer_not_offered', 'Tahle odpověď mezi možnostmi není.');
    }

    /**
     * Stejná hodnota: stejné klíče a stejné hodnoty včetně typu, v libovolném pořadí klíčů
     * (možnost je z `jsonb`, které klíče přeskládá).
     *
     * @param  array<array-key, mixed>  $a
     * @param  array<array-key, mixed>  $b
     */
    private static function same(array $a, array $b): bool
    {
        return json_encode(self::sorted($a)) === json_encode(self::sorted($b));
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function sorted(array $value): array
    {
        ksort($value);

        return array_map(fn (mixed $item) => is_array($item) ? self::sorted($item) : $item, $value);
    }

    /**
     * Hodnota bez možností: druh, který slot bere, platný podle schématu a pravidel druhu, bez odkazu.
     *
     * @param  array<string, mixed>  $value
     *
     * @throws Rejection
     */
    private function free(string $key, array $value, SentenceKind $kind): SlotValue
    {
        $valueKind = $value['kind'] ?? null;
        $read = is_string($valueKind) && $kind->slots()->accepts($key, new SlotValue($value))
            && SchemaValidator::violations((string) json_encode($this->values->schema($valueKind)), (string) json_encode($value)) === []
            && $this->values->valid($value) ? $this->values->read($value) : null;

        if ($read === null || $this->values->reference($read) !== null) {
            throw new Rejection('invalid_answer', 'Tahle hodnota se k otázce nehodí.');
        }

        return $read;
    }
}
