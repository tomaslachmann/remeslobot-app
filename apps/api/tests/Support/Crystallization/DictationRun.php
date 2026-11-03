<?php

namespace Tests\Support\Crystallization;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\DictationWindow;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Stabilizer;
use App\Domain\Crystallization\Transcript\Transcript;
use App\Domain\Crystallization\Transcript\TranscriptSegment;
use App\Domain\Crystallization\WindowResult;

/**
 * Posloupnost oken jednoho diktátu nad stabilizátorem s {@see FakeSentenceKind}. Segmenty
 * dostávají `segment_id` `s1`, `s2`… v pořadí, v jakém přišly.
 */
final class DictationRun
{
    public readonly FakeSentenceKind $kind;

    private readonly Stabilizer $stabilizer;

    private Block $block;

    /** @var list<TranscriptSegment> */
    private array $segments = [];

    public function __construct()
    {
        $this->kind = new FakeSentenceKind;
        $this->stabilizer = new Stabilizer(new SentenceKinds([$this->kind]));
        $this->block = new Block;
    }

    public static function value(string $value): SlotValue
    {
        return new SlotValue(['druh' => 'text', 'hodnota' => $value]);
    }

    /**
     * @param  array<string, string|null>  $changes  `zmeny`: klíč slotu → hodnota, `null` = smazat
     * @param  list<array{string, string, int, int}>  $corrections  `opravy`: slot, segment, od, do
     * @param  array<string, string>  $questions  `nejasne`: klíč slotu → otázka
     * @param  non-empty-list<string>  $segments  texty nových finálních segmentů okna
     */
    public function window(array $changes = [], array $corrections = [], array $questions = [], array $segments = ['a pak ještě dvě hodiny práce']): WindowResult
    {
        foreach ($segments as $text) {
            $this->segment($text);
        }

        $slotChanges = [];
        foreach ($changes as $slot => $value) {
            $slotChanges[] = $value === null ? SlotChange::clear($slot) : SlotChange::set($slot, self::value($value));
        }

        $slotQuestions = [];
        foreach ($questions as $slot => $text) {
            $slotQuestions[] = new SlotQuestion($slot, $text);
        }

        return $this->apply(new Delta(
            FakeSentenceKind::NAME,
            $slotChanges,
            array_map(fn (array $correction) => new SlotCorrection(...$correction), $corrections),
            $slotQuestions,
        ));
    }

    /** Okno se surovou deltou (property test skládá i rozporné položky). */
    public function apply(Delta $delta): WindowResult
    {
        /** @var non-empty-list<TranscriptSegment> $segments */
        $segments = $this->segments;
        $result = $this->stabilizer->apply($this->block, new DictationWindow(new Transcript($segments), $delta));
        $this->block = $result->block;

        return $result;
    }

    /** Přidá finální segment bez okna (property test si segmenty skládá sám). */
    public function segment(string $text): string
    {
        $this->segments[] = new TranscriptSegment($id = 's'.(count($this->segments) + 1), $text);

        return $id;
    }

    /** @return list<TranscriptSegment> */
    public function segments(): array
    {
        return $this->segments;
    }

    public function lock(string $slot): self
    {
        $this->block = $this->block->lock($slot);

        return $this;
    }

    public function block(): Block
    {
        return $this->block;
    }

    /**
     * @param  list<DiscardedEntry>  $discarded
     * @return list<string> `slot:důvod`
     */
    public static function reasons(array $discarded): array
    {
        return array_map(fn (DiscardedEntry $entry) => $entry->slot.':'.$entry->reason->value, $discarded);
    }
}
