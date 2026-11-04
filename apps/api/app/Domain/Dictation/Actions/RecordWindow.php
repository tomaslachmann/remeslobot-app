<?php

namespace App\Domain\Dictation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Dictation\Dictation;
use App\Domain\Dictation\Records\SegmentRecord;
use App\Domain\Dictation\Records\WindowRecord;
use App\Domain\Dictation\Windows\IncomingSegment;

/**
 * Zapíše přijaté okno diktátu: nové segmenty za ty, které diktát má, okno s `seq` a u živého
 * okna blok po stabilizátoru, opravy se dvěma sloty a kolik segmentů model viděl. Pod zámkem
 * řádku diktátu ověří, že `seq` je vyšší než poslední přijaté (jinak `stale_window`) a diktát
 * neskončil (`dictation_finished`).
 *
 * Třída rizika jako {@see StartDictation}.
 */
final readonly class RecordWindow implements Action, CustomerNever, Free
{
    /**
     * @param  list<array{segment_id: string, text: string, start_ms: int, end_ms: int}>  $segments  nové segmenty okna v pořadí
     * @param  array{sentence_kind: string|null, rows: list<string>, slots: list<array<string, mixed>>}|null  $block  blok po stabilizátoru; `null` u okna mimo živost
     * @param  list<list<string>>  $corrections  opravy okna, které jmenovaly víc slotů
     */
    public function __construct(
        public string $dictationId,
        public string $windowId,
        public int $seq,
        public array $segments,
        public ?array $block = null,
        public array $corrections = [],
        public ?string $turnId = null,
        public ?string $remainder = null,
    ) {}

    /**
     * Segmenty okna jako vstup akce.
     *
     * @param  list<IncomingSegment>  $segments
     * @return list<array{segment_id: string, text: string, start_ms: int, end_ms: int}>
     */
    public static function segments(array $segments): array
    {
        return array_map(fn (IncomingSegment $segment) => [
            'segment_id' => $segment->segmentId, 'text' => $segment->text, 'start_ms' => $segment->startMs, 'end_ms' => $segment->endMs,
        ], $segments);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $dictation = Dictation::query()->whereKey($this->dictationId)->lockForUpdate()->firstOrFail();

        if ($dictation->finished()) {
            throw new Rejection('dictation_finished', 'Diktát už skončil.');
        }
        if ($this->seq <= $dictation->last_seq) {
            throw new Rejection('stale_window', 'Novější okno diktátu už přišlo.');
        }

        WindowRecord::query()->create([
            'id' => $this->windowId,
            'dictation_id' => $dictation->id,
            'seq' => $this->seq,
            'live' => $this->block !== null,
            'turn_id' => $this->turnId,
            'remainder' => $this->remainder,
            'received_at' => now(),
        ]);
        $count = $this->append($dictation);
        $dictation->last_seq = $this->seq;

        if ($this->block !== null) {
            $dictation->block = $this->block;
            $dictation->live_windows++;
            $dictation->seen_segments = $count;
            $dictation->corrections = [...$dictation->corrections, ...$this->corrections];
        }
        $dictation->save();

        return ['window_id' => $this->windowId];
    }

    /** Připíše segmenty, které diktát ještě nemá; vrátí, kolik segmentů diktát pak má. */
    private function append(Dictation $dictation): int
    {
        $known = SegmentRecord::query()->where('dictation_id', $dictation->id)->pluck('segment_id')->all();
        $position = count($known);

        foreach ($this->segments as $segment) {
            if (in_array($segment['segment_id'], $known, true)) {
                continue;
            }
            SegmentRecord::query()->create([
                'dictation_id' => $dictation->id,
                'window_id' => $this->windowId,
                'segment_id' => $segment['segment_id'],
                'position' => $position++,
                'content' => $segment['text'],
                'start_ms' => $segment['start_ms'],
                'end_ms' => $segment['end_ms'],
            ]);
            $known[] = $segment['segment_id'];
        }

        return $position;
    }
}
