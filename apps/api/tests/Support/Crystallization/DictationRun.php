<?php

namespace Tests\Support\Crystallization;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\Delta;
use App\Domain\Crystallization\Delta\NewRow;
use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\DictationWindow;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Stabilizer;
use App\Domain\Crystallization\Transcript\Transcript;
use App\Domain\Crystallization\Transcript\TranscriptSegment;
use App\Domain\Crystallization\WindowResult;
use App\Support\Time\Timezone;
use DateTimeImmutable;

/**
 * Posloupnost oken jednoho diktátu nad stabilizátorem s {@see FakeSentenceKind}. Segmenty
 * dostávají `segment_id` `s1`, `s2`… v pořadí, v jakém přišly; všechna okna běží ve stejném
 * čase {@see self::context()}.
 */
final class DictationRun
{
    public readonly FakeSentenceKind $kind;

    private readonly Stabilizer $stabilizer;

    private Block $block;

    /** @var list<TranscriptSegment> */
    private array $segments = [];

    /** @param  SentenceKind  ...$others  další druhy vět v registru (přepnutí druhu) */
    public function __construct(SentenceKind ...$others)
    {
        $this->kind = new FakeSentenceKind;
        $this->stabilizer = new Stabilizer(new SentenceKinds([$this->kind, ...$others]));
        $this->block = new Block;
    }

    public static function value(string $value): SlotValue
    {
        return new SlotValue(['kind' => 'text', 'said' => $value]);
    }

    public static function context(): ValueContext
    {
        return new ValueContext(new DateTimeImmutable('2026-11-03T09:30:00Z'), Timezone::fromName('Europe/Prague'));
    }

    /**
     * @param  array<string, string|null>  $changes  `changes`: klíč slotu → hodnota, `null` = smazat
     * @param  list<array{string, string, int, int}>  $corrections  `corrections`: slot, segment, od, do
     * @param  array<string, string>  $questions  `questions`: klíč slotu → otázka
     * @param  non-empty-list<string>  $segments  texty nových finálních segmentů okna
     * @param  array<string, array<string, string>>  $rows  `new_rows`: `tmp_id` → (pole řádku → hodnota)
     * @param  string  $kind  `sentence_kind`, který model v okně vrátil
     */
    public function window(array $changes = [], array $corrections = [], array $questions = [], array $segments = ['a pak ještě dvě hodiny práce'], array $rows = [], string $kind = FakeSentenceKind::NAME): WindowResult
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
            $kind,
            $slotChanges,
            array_map(fn (array $correction) => new SlotCorrection(...$correction), $corrections),
            $slotQuestions,
            array_map(fn (string|int $tmpId, array $values) => new NewRow((string) $tmpId, array_map(self::value(...), $values)), array_keys($rows), $rows),
        ));
    }

    /** Okno se surovou deltou (property test skládá i rozporné položky), volitelně v jiném čase. */
    public function apply(Delta $delta, ?ValueContext $context = null): WindowResult
    {
        $result = $this->stabilizer->apply($this->block, new DictationWindow(new Transcript($this->segments), $delta, $context ?? self::context()));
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
