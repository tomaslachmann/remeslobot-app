<?php

namespace App\Domain\Dictation\Passes;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Transcript\TranscriptSegment;
use DateTimeZone;
use IntlDateFormatter;

/**
 * Proměnná část otázky průchodu diktátu (návrh §3.2): dnešek a čas firmy a blok se stavem slotů
 * v systému, přepis po segmentech jako první zpráva. Model vidí jen sloty druhu věty bloku
 * (zamčené jako `locked`); segmenty po těch, které už viděl, mají `new: true`.
 */
final readonly class PassPrompt
{
    /** Šablona systému: čas firmy, pásmo a blok jako JSON. */
    public const string SYSTEM = "Teď je %s (pásmo firmy %s).\n\nBlok:\n%s";

    /** Pole první zprávy a jednoho segmentu v ní. */
    public const array MESSAGE = ['final_pass', 'segments' => ['segment_id', 'text', 'new']];

    private const int JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function __construct(private SentenceKinds $kinds) {}

    /**
     * Šablona otázky pro verzi agenta: co je na ní pro všechny firmy stejné.
     *
     * @return list<mixed>
     */
    public static function template(): array
    {
        return [self::SYSTEM, self::MESSAGE];
    }

    public function system(Block $block, ValueContext $context): string
    {
        $kind = $block->sentenceKind;
        $slots = $kind === null ? [] : $block->slotsOf($this->kinds->get($kind)->slots());
        $zone = $context->timezone->name;
        $now = IntlDateFormatter::formatObject($context->now->setTimezone(new DateTimeZone($zone)), 'EEEE d. M. yyyy, H:mm', 'cs_CZ');

        return sprintf(self::SYSTEM, $now, $zone, json_encode([
            'sentence_kind' => $kind,
            'rows' => $block->rows(),
            'slots' => array_map(fn (Slot $slot) => $slot->toArray(), $slots),
        ], self::JSON));
    }

    /**
     * @param  list<TranscriptSegment>  $segments  všechny segmenty diktátu v pořadí
     * @param  int  $seen  kolik prvních segmentů model už viděl
     */
    public function message(array $segments, int $seen, bool $final): string
    {
        return json_encode([
            'final_pass' => $final,
            'segments' => array_map(fn (TranscriptSegment $segment, int $position) => [
                'segment_id' => $segment->id,
                'text' => $segment->text,
                'new' => ! $final && $position >= $seen,
            ], $segments, array_keys($segments)),
        ], self::JSON);
    }
}
