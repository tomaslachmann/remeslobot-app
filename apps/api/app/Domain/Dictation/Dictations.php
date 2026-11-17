<?php

namespace App\Domain\Dictation;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\TurnAbandoned;
use App\Domain\Company\Company;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Transcript\TranscriptSegment;
use App\Domain\Dictation\Actions\AnswerQuestion;
use App\Domain\Dictation\Actions\AppendSegments;
use App\Domain\Dictation\Actions\FinishDictation;
use App\Domain\Dictation\Actions\RecordWindow;
use App\Domain\Dictation\Actions\StartDictation;
use App\Domain\Dictation\Approval\BlockApproval;
use App\Domain\Dictation\Corrections\OpenCorrection;
use App\Domain\Dictation\Corrections\OpenCorrections;
use App\Domain\Dictation\Passes\DictationPasses;
use App\Domain\Dictation\Preview\Totals;
use App\Domain\Dictation\Questions\BlockCheck;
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
 * oknech, 3 minutách nebo nad měkkým stropem útraty ({@see DictationLimits}) okna jen doplní
 * segmenty a blok dokončí finální průchod na konci diktátu. Hotový blok jde po konci ke schválení
 * ({@see BlockApproval}); blok s otázkami až po odpovědích řemeslníka ({@see answer()}).
 *
 * Diktát vidí a posílá jen ten, kdo ho začal; cizí i neexistující diktát je 404.
 * Volá se mimo transakci požadavku: model se volá bez otevřené transakce.
 */
final readonly class Dictations
{
    /** Odmítnutí okna, které už není nejnovější (`RecordWindow`). */
    private const string STALE = 'stale_window';

    public function __construct(
        private Actions $actions,
        private DictationLock $lock,
        private DictationPasses $passes,
        private FinalQuestions $questions,
        private SentenceKinds $kinds,
        private DictationLimits $limits,
        private BlockApproval $approval,
        private Totals $totals,
        private BlockCheck $check,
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
     * Okno diktátu `$seq` s finálními segmenty; segment, který diktát už má, se přeskočí. Nové
     * segmenty se uloží hned, ještě před modelem; model dostane okno, když je diktát živý a má
     * segmenty, které model ještě neviděl.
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
                return $this->stale($dictation, $seq, $now);
            }
            $live = $this->limits->live($dictation, $now);
            $count = $this->run($actor, new AppendSegments($dictationId, $seq, AppendSegments::segments($segments)))['segments'] ?? null;
            $windowId = (string) Str::uuid7();

            if (! $live || $count === $dictation->seen_segments) {
                $outcome = $live ? WindowOutcome::Unchanged : WindowOutcome::NotLive;
                $this->run($actor, new RecordWindow($dictationId, $windowId, $seq, $dictation->last_seq, $live, $outcome));

                return $this->view($companyId, $dictationId, $now, $outcome);
            }
            $all = $this->segments($companyId, $dictationId);

            try {
                $pass = $this->passes->window($companyId, $dictationId, $dictation->block(), $all, $dictation->seen_segments, $this->context($companyId, $now), $windowId, $this->lastWindow($companyId, $dictationId), $dictation->openCorrections());
            } catch (TurnAbandoned) {
                // Zámek vypršel během modelu a tah převzalo novější okno: výsledek se zahodí.
                return $this->stale($dictation, $seq, $now);
            }
            $corrections = OpenCorrections::after($dictation->openCorrections(), $pass->raised, $dictation->block(), $pass->block);

            try {
                $this->run($actor, new RecordWindow(
                    $dictationId, $windowId, $seq, $dictation->last_seq, true, WindowOutcome::Processed, $pass->block->toArray(),
                    self::arrays($corrections), count($all), $pass->turnId, $pass->remainder === '' ? null : $pass->remainder,
                ));
            } catch (Rejection $rejection) {
                // Zámek vypršel během modelu a diktát mezitím změnilo jiné okno: výsledek se zahodí.
                return $rejection->reasonCode === self::STALE ? $this->stale($dictation, $seq, $now) : throw $rejection;
            }

            return $this->view($companyId, $dictationId, $now, WindowOutcome::Processed);
        });
    }

    /**
     * Řemeslník domluvil (nebo gateway diktát ukončila): finální průchod přes celý diktát, kontrola
     * bloku proti datům firmy ({@see BlockCheck}), otázky po domluvení, konec a návrhy ke schválení z hotového bloku. Diktát, který už skončil (i souběžným
     * koncem), vrátí, jak skončil, a návrhy, které po pádu požadavku nevznikly, založí.
     * Tah diktátu, který po pádu požadavku zůstal běžet, ukončí.
     *
     * @throws Rejection `dictation_busy`, `dictation_changed`
     */
    public function finish(Actor $actor, string $dictationId): DictationView
    {
        [$companyId, $userId] = self::owner($actor);

        return $this->lock->hold($companyId, $dictationId, function () use ($actor, $companyId, $userId, $dictationId): DictationView {
            $dictation = $this->owned($companyId, $userId, $dictationId);
            $now = CarbonImmutable::now();

            if ($dictation->finished()) {
                $this->approval->raise($companyId, $dictationId);

                return $this->view($companyId, $dictationId, $now);
            }
            $this->passes->abandon($companyId, $dictationId);
            $segments = $this->segments($companyId, $dictationId);
            [$block, $corrections, $remainder] = [$dictation->block(), $dictation->openCorrections(), null];

            if ($segments !== []) {
                try {
                    $pass = $this->passes->final($companyId, $dictationId, $block, $segments, $this->context($companyId, $now), $this->lastWindow($companyId, $dictationId) ?? $dictationId, $corrections);
                } catch (TurnAbandoned) {
                    // Zámek vypršel během modelu a diktát převzal jiný požadavek (souběžný konec, okno).
                    return $this->superseded($companyId, $dictationId, $now);
                }
                $corrections = OpenCorrections::after($corrections, $pass->raised, $block, $pass->block);
                [$block, $remainder] = [$pass->block, $pass->remainder === '' ? null : $pass->remainder];
            }
            $block = CompanyContext::run($companyId, fn () => $this->check->of($block));
            $questions = $this->questions->of($companyId, $block, $corrections);
            $this->run($actor, new FinishDictation($dictationId, $dictation->last_seq, count($segments), $block->toArray(), self::arrays($corrections), $questions, $remainder));
            $this->approval->raise($companyId, $dictationId);

            return $this->view($companyId, $dictationId, $now);
        });
    }

    /**
     * Odpověď řemeslníka na otázku po domluvení (#1149): otázka je `slots` a `correction` ze stavu
     * diktátu. Po poslední odpovědi vzniknou návrhy z doplněného bloku stejnou cestou jako po konci;
     * opakovaná odpověď se stejným `$idempotencyKey` vrátí stav bez nového zápisu.
     *
     * @param  list<string>  $slots
     * @param  array{segment_id: string, from: int, to: int}|null  $correction
     * @param  array<string, mixed>|null  $value
     *
     * @throws Rejection `dictation_not_finished`, `question_not_open`, `invalid_answer`, `answer_not_offered`, `no_proposed_value`
     */
    public function answer(Actor $actor, string $dictationId, array $slots, ?array $correction, ?string $slot, ?array $value, string $idempotencyKey): DictationView
    {
        [$companyId, $userId] = self::owner($actor);
        $this->owned($companyId, $userId, $dictationId);
        $result = $this->actions->run($actor, new AnswerQuestion($dictationId, $slots, $correction, $slot, $value), $idempotencyKey);

        if (! $result->ok()) {
            throw new Rejection($result->rejectionCode('rejected'), $result->reason ?? 'Odpověď se nepovedlo zapsat.');
        }
        $this->approval->raise($companyId, $dictationId);

        return $this->view($companyId, $dictationId, CarbonImmutable::now());
    }

    /**
     * Konec, který převzal jiný požadavek: skončený diktát vrátí, jak skončil, jinak se změnil.
     *
     * @throws Rejection `dictation_changed`
     */
    private function superseded(string $companyId, string $dictationId, CarbonImmutable $now): DictationView
    {
        $this->approval->raise($companyId, $dictationId);
        $view = $this->view($companyId, $dictationId, $now);

        return $view->finished ? $view : throw new Rejection('dictation_changed', 'Diktát se během konce změnil. Pošli konec znovu.');
    }

    /** Zastaralé okno: zahodí se bez zápisu a vrátí platný stav. */
    private function stale(Dictation $dictation, int $seq, CarbonImmutable $now): DictationView
    {
        Log::info('Zastaralé okno diktátu se zahodilo.', ['dictation_id' => $dictation->id, 'seq' => $seq]);

        return $this->view($dictation->company_id, $dictation->id, $now, WindowOutcome::Stale);
    }

    /**
     * @param  list<OpenCorrection>  $corrections
     * @return list<array<string, mixed>>
     */
    private static function arrays(array $corrections): array
    {
        return array_map(fn (OpenCorrection $correction) => $correction->toArray(), $corrections);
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
        [$dictation, $totals] = CompanyContext::run($companyId, function () use ($dictationId): array {
            $dictation = Dictation::query()->findOrFail($dictationId);

            return [$dictation, $this->totals->current($dictation->block())];
        });

        return DictationView::of($dictation, $this->kinds, $this->limits->live($dictation, $now), $outcome, $this->approval->idsOf($dictation), $totals);
    }

    /**
     * @return array<string, mixed> data výsledku akce
     *
     * @throws Rejection
     */
    private function run(Actor $actor, Action $action): array
    {
        $result = $this->actions->run($actor, $action);

        return $result->ok() ? $result->data : throw new Rejection($result->rejectionCode('rejected'), $result->reason ?? 'Zápis diktátu se nepovedl.');
    }
}
