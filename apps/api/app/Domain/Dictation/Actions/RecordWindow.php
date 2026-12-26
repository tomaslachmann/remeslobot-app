<?php

namespace App\Domain\Dictation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Dictation\Dictation;
use App\Domain\Dictation\Records\WindowRecord;
use App\Domain\Dictation\Windows\WindowOutcome;

/**
 * Zapíše přijaté okno diktátu (segmenty už uložila {@see AppendSegments}): okno s `seq`, jestli
 * přišlo během živosti, co se s ním stalo, a u okna zpracovaného modelem blok po stabilizátoru,
 * otevřené opravy a kolik segmentů model viděl.
 *
 * Pod zámkem řádku diktátu ověří, že diktát neskončil (`dictation_finished`), `seq` je vyšší než
 * poslední přijaté a poslední přijaté je pořád to, nad kterým okno model zpracoval (jinak
 * `stale_window`): kdyby zámek diktátu vypršel během volání modelu a mezitím prošlo jiné okno,
 * starší výsledek ho nepřepíše.
 *
 * Třída rizika jako {@see StartDictation}.
 */
final readonly class RecordWindow implements Action, CustomerNever, Free, PersonalInput
{
    /**
     * @param  int  $expectedLastSeq  poslední přijaté `seq`, nad kterým okno běželo
     * @param  array{sentence_kind: string|null, rows: list<string>, slots: list<array<string, mixed>>}|null  $block  blok po stabilizátoru; `null`, když model okno nezpracoval
     * @param  list<array<string, mixed>>  $corrections  otevřené opravy diktátu po okně (`OpenCorrection::toArray()`)
     * @param  int  $seenSegments  kolik segmentů model po okně viděl
     */
    public function __construct(
        public string $dictationId,
        public string $windowId,
        public int $seq,
        public int $expectedLastSeq,
        public bool $live,
        public WindowOutcome $outcome,
        public ?array $block = null,
        public array $corrections = [],
        public int $seenSegments = 0,
        public ?string $turnId = null,
        public ?string $remainder = null,
    ) {}

    public static function personalInput(): array
    {
        return ['block', 'corrections', 'remainder'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $dictation = self::current($this->dictationId, $this->seq);

        if ($dictation->last_seq !== $this->expectedLastSeq) {
            throw new Rejection('stale_window', 'Diktát mezitím změnilo jiné okno.');
        }
        WindowRecord::query()->create([
            'id' => $this->windowId,
            'dictation_id' => $dictation->id,
            'seq' => $this->seq,
            'live' => $this->live,
            'outcome' => $this->outcome->value,
            'turn_id' => $this->turnId,
            'remainder' => $this->remainder,
            'received_at' => now(),
        ]);
        $dictation->last_seq = $this->seq;

        if ($this->block !== null) {
            $dictation->block = $this->block;
            $dictation->live_windows++;
            $dictation->seen_segments = $this->seenSegments;
            $dictation->corrections = $this->corrections;
        }
        $dictation->save();

        return ['window_id' => $this->windowId];
    }

    /**
     * Diktát pod zámkem řádku, do kterého ještě smí okno `$seq`.
     *
     * @throws Rejection `dictation_finished`, `stale_window`
     */
    public static function current(string $dictationId, int $seq): Dictation
    {
        $dictation = Dictation::query()->whereKey($dictationId)->lockForUpdate()->firstOrFail();

        if ($dictation->finished()) {
            throw new Rejection('dictation_finished', 'Diktát už skončil.');
        }
        if ($seq <= $dictation->last_seq) {
            throw new Rejection('stale_window', 'Novější okno diktátu už přišlo.');
        }

        return $dictation;
    }
}
