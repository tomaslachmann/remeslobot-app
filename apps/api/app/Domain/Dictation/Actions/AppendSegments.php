<?php

namespace App\Domain\Dictation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Dictation\Records\SegmentRecord;
use App\Domain\Dictation\Windows\IncomingSegment;

/**
 * Uloží nové finální segmenty okna `seq` hned po přijetí, ještě před voláním modelu (rozhodnutí
 * manažera k PR #466): když model selže, finální průchod je i tak dostane. Poslední přijaté
 * `seq` neposouvá, to dělá až {@see RecordWindow}. Segment, který diktát má, přeskočí. Pod zámkem
 * řádku diktátu odmítne skončený diktát (`dictation_finished`) a okno, které už není nejnovější
 * (`stale_window`).
 *
 * Třída rizika jako {@see StartDictation}.
 */
final readonly class AppendSegments implements Action, CustomerNever, Free, PersonalInput
{
    /** @param  list<array{segment_id: string, text: string, start_ms: int, end_ms: int}>  $segments  segmenty okna v pořadí */
    public function __construct(public string $dictationId, public int $seq, public array $segments) {}

    public static function personalInput(): array
    {
        return ['segments'];
    }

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
        $dictation = RecordWindow::current($this->dictationId, $this->seq);
        $known = SegmentRecord::query()->where('dictation_id', $dictation->id)->pluck('segment_id')->all();
        $position = count($known);

        foreach ($this->segments as $segment) {
            if (in_array($segment['segment_id'], $known, true)) {
                continue;
            }
            SegmentRecord::query()->create([
                'dictation_id' => $dictation->id,
                'seq' => $this->seq,
                'segment_id' => $segment['segment_id'],
                'position' => $position++,
                'content' => $segment['text'],
                'start_ms' => $segment['start_ms'],
                'end_ms' => $segment['end_ms'],
            ]);
            $known[] = $segment['segment_id'];
        }

        return ['segments' => $position];
    }
}
