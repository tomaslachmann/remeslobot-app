<?php

namespace App\Domain\Dictation;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Transcript\TranscriptSegment;
use App\Domain\Dictation\Actions\FinishDictation;
use App\Domain\Dictation\Actions\RecordWindow;
use App\Domain\Dictation\Actions\StartDictation;
use App\Domain\Dictation\Passes\DictationPasses;
use App\Domain\Dictation\Questions\FinalQuestions;
use App\Domain\Dictation\Records\SegmentRecord;
use App\Domain\Dictation\Records\WindowRecord;
use App\Domain\Dictation\Windows\IncomingSegment;
use App\Domain\Dictation\Windows\WindowOutcome;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;

/**
 * Okna a konec diktátu (ADR 0042, návrh §3.1; #268). Všechno nad jedním diktátem běží sériově
 * pod {@see DictationLock}: okno s `seq` nižším nebo stejným jako poslední přijaté se zahodí
 * (zastaralé, nebo opakované po ztracené odpovědi) a vrátí platný stav. Živé okno projde modelem
 * a stabilizátorem a POST okna vrátí stav slotů hned (kontrakt pro relé #108). Po 40 živých
 * oknech nebo 3 minutách ({@see DictationLimits}) okna jen doplní segmenty a blok dokončí
 * finální průchod na konci diktátu.
 *
 * Diktát vidí a posílá jen ten, kdo ho začal; cizí i neexistující diktát je 404.
 * Volá se mimo transakci požadavku: model se volá bez otevřené transakce.
 */
final readonly class Dictations
{
    public function __construct(
        private Actions $actions,
        private DictationLock $lock,
        private DictationPasses $passes,
        private FinalQuestions $questions,
        private SentenceKinds $kinds,
    ) {}

    /**
     * Začne diktát aktéra; `$idempotencyKey` je klíč požadavku, opakování vrátí tentýž diktát.
     *
     * @throws Rejection
     */
    public function start(Actor $actor, string $idempotencyKey): DictationView
    {
        [$companyId, $userId] = self::owner($actor);
        $result = $this->actions->run($actor, new StartDictation($userId), $idempotencyKey);
        $id = $result->ok() && is_string($result->data['dictation_id'] ?? null) ? $result->data['dictation_id']
            : throw new Rejection($result->rejectionCode('rejected'), $result->reason ?? 'Diktát se nepovedlo začít.');

        return $this->view($companyId, $id, CarbonImmutable::now());
    }

    /**
     * Okno diktátu `$seq` s finálními segmenty; segment, který diktát už má, se přeskočí.
     *
     * @param  list<IncomingSegment>  $segments
     *
     * @throws Rejection `dictation_finished`, `dictation_busy`
     */
    public function window(Actor $actor, string $dictationId, int $seq, array $segments): DictationView
    {
        [$companyId, $userId] = self::owner($actor);

        return $this->lock->hold($companyId, $dictationId, function () use ($actor, $companyId, $userId, $dictationId, $seq, $segments): DictationView {
            $dictation = $this->owned($companyId, $userId, $dictationId);
            $now = CarbonImmutable::now();

            if ($dictation->finished()) {
                throw new Rejection('dictation_finished', 'Diktát už skončil.');
            }
            if ($seq <= $dictation->last_seq) {
                Log::info('Zastaralé okno diktátu se zahodilo.', ['dictation_id' => $dictationId, 'seq' => $seq, 'last_seq' => $dictation->last_seq]);

                return DictationView::of($dictation, $this->kinds, $now, WindowOutcome::Stale);
            }
            $stored = $this->segments($companyId, $dictationId);
            $known = array_fill_keys(array_map(fn (TranscriptSegment $segment) => $segment->id, $stored), true);
            $new = array_values(array_filter($segments, fn (IncomingSegment $segment) => ! isset($known[$segment->segmentId])));
            $windowId = (string) Str::uuid7();
            $live = DictationLimits::live($dictation, $now);

            if (! $live || $new === []) {
                $this->run($actor, new RecordWindow($dictationId, $windowId, $seq, RecordWindow::segments($new)));

                return $this->view($companyId, $dictationId, $now, $live ? WindowOutcome::Unchanged : WindowOutcome::NotLive);
            }
            $all = [...$stored, ...array_map(fn (IncomingSegment $segment) => new TranscriptSegment($segment->segmentId, $segment->text), $new)];
            $pass = $this->passes->window($companyId, $dictationId, $dictation->block(), $all, $dictation->seen_segments, $this->context($companyId, $now), $windowId, $this->lastWindow($companyId, $dictationId));
            $this->run($actor, new RecordWindow(
                $dictationId, $windowId, $seq, RecordWindow::segments($new), $pass->block->toArray(), $pass->corrections, $pass->turnId, $pass->remainder === '' ? null : $pass->remainder,
            ));

            return $this->view($companyId, $dictationId, $now, WindowOutcome::Processed);
        });
    }

    /**
     * Řemeslník domluvil (nebo gateway diktát ukončila): finální průchod přes celý diktát, otázky
     * po domluvení a konec. Diktát, který už skončil, vrátí, jak skončil.
     *
     * TODO(#269): hotový blok jako návrh ke schválení a otázky po domluvení řemeslníkovi.
     *
     * @throws Rejection `dictation_busy`
     */
    public function finish(Actor $actor, string $dictationId): DictationView
    {
        [$companyId, $userId] = self::owner($actor);

        return $this->lock->hold($companyId, $dictationId, function () use ($actor, $companyId, $userId, $dictationId): DictationView {
            $dictation = $this->owned($companyId, $userId, $dictationId);
            $now = CarbonImmutable::now();

            if ($dictation->finished()) {
                return DictationView::of($dictation, $this->kinds, $now);
            }
            $segments = $this->segments($companyId, $dictationId);
            $block = $dictation->block();
            $corrections = [];

            if ($segments !== []) {
                $pass = $this->passes->final($companyId, $dictationId, $block, $segments, $this->context($companyId, $now), $this->lastWindow($companyId, $dictationId) ?? $dictationId);
                [$block, $corrections] = [$pass->block, $pass->corrections];
            }
            $questions = $this->questions->of($block, [...$dictation->corrections, ...$corrections]);
            $this->run($actor, new FinishDictation($dictationId, $block->toArray(), $corrections, $questions));

            return $this->view($companyId, $dictationId, $now);
        });
    }

    /** @return array{string, string} firma a uživatel aktéra */
    private static function owner(Actor $actor): array
    {
        return [$actor->companyId ?? throw new LogicException('Diktát je ve firmě.'), strtolower($actor->id ?? throw new LogicException('Diktát má uživatele.'))];
    }

    private function owned(string $companyId, string $userId, string $dictationId): Dictation
    {
        return CompanyContext::run($companyId, fn () => Dictation::query()->whereKey($dictationId)->where('user_id', $userId)->first())
            ?? throw (new ModelNotFoundException)->setModel(Dictation::class, [$dictationId]);
    }

    /** @return list<TranscriptSegment> */
    private function segments(string $companyId, string $dictationId): array
    {
        $records = CompanyContext::run($companyId, fn () => SegmentRecord::query()->where('dictation_id', $dictationId)->orderBy('position')->get()->all());

        return array_values(array_map(fn (SegmentRecord $segment) => $segment->segment(), $records));
    }

    private function lastWindow(string $companyId, string $dictationId): ?string
    {
        $id = CompanyContext::run($companyId, fn () => WindowRecord::query()->where('dictation_id', $dictationId)->orderByDesc('seq')->value('id'));

        return is_string($id) ? $id : null;
    }

    /** Čas přijetí okna a pásmo firmy pro pravidla nad hodnotou. */
    private function context(string $companyId, CarbonImmutable $now): ValueContext
    {
        return new ValueContext($now, CompanyContext::run($companyId, fn () => Company::current()->timezone));
    }

    private function view(string $companyId, string $dictationId, CarbonImmutable $now, ?WindowOutcome $outcome = null): DictationView
    {
        return DictationView::of(CompanyContext::run($companyId, fn () => Dictation::query()->findOrFail($dictationId)), $this->kinds, $now, $outcome);
    }

    /** @throws Rejection */
    private function run(Actor $actor, Action $action): void
    {
        $result = $this->actions->run($actor, $action);

        if (! $result->ok()) {
            throw new Rejection($result->rejectionCode('rejected'), $result->reason ?? 'Zápis diktátu se nepovedl.');
        }
    }
}
