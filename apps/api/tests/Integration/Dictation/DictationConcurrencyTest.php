<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\FakeModel;
use App\Domain\Crystallization\Block;
use App\Domain\Dictation\Actions\AppendSegments;
use App\Domain\Dictation\Actions\FinishDictation;
use App\Domain\Dictation\Actions\RecordWindow;
use App\Domain\Dictation\Dictation;
use App\Domain\Dictation\DictationLock;
use App\Domain\Dictation\Dictations;
use App\Domain\Dictation\DictationView;
use App\Domain\Dictation\Windows\IncomingSegment;
use App\Domain\Dictation\Windows\WindowOutcome;
use App\Support\Locks\SharedLocks;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Dictation\DictationReplies;

/*
 * Okna i konec jednoho diktátu se zpracují sériově (#268, návrh §3.1): co přijde, zatímco
 * předchozí čeká na model, zámek nedostane. Kdyby zámek vypršel uprostřed práce, zápis okna
 * i konce ověří, že se diktát mezitím nezměnil. Se skutečným commitem, protože zámek diktátu je
 * ve sdílené databázové cache.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $company = Companies::create('Hájek podlahy');
    $user = Companies::user();
    Companies::addMember($company, $user);
    $this->actor = Actor::tradesman($company->id, $user->id);
    $this->dictations = app(Dictations::class);
    $this->dictation = $this->dictations->start($this->actor, (string) Str::uuid7())->id;
    // Okno nebo konec, který na zámek nečeká: obsazený zámek je hned `dictation_busy`.
    $this->impatient = app()->make(Dictations::class, ['lock' => new DictationLock(0)]);
});

/** @return list<IncomingSegment> */
function concurrentSegments(int $count): array
{
    return array_map(fn (int $i) => new IncomingSegment("s{$i}", "část {$i}", $i * 1000, $i * 1000 + 900), range(1, $count));
}

/** Kód odmítnutí, které `$work` vyhodí; `null`, když projde. */
function concurrentRejection(Closure $work): ?string
{
    try {
        $work();
    } catch (Rejection $rejection) {
        return $rejection->reasonCode;
    }

    return null;
}

/** Zámek diktátu vyprší (jako by volání modelu trvalo déle než jeho TTL). */
function concurrentLockExpires(mixed $test): void
{
    SharedLocks::lock(DictationLock::key($test->actor->companyId, $test->dictation), 1)->forceRelease();
}

/** @return list<int> */
function concurrentWindows(string $company): array
{
    return CompanyContext::run($company, fn () => DB::table('dictation_windows')->orderBy('seq')->pluck('seq')->map(fn ($seq) => (int) $seq)->all());
}

it('okno, které přijde během zpracování předchozího, nedostane zámek a model ho nezpracuje souběžně', function () {
    $busy = null;
    $model = FakeModel::swap([
        function () use (&$busy) {
            $busy = concurrentRejection(fn () => $this->impatient->window($this->actor, $this->dictation, 2, concurrentSegments(2)));

            return DictationReplies::router('appointment', null);
        },
        DictationReplies::appointment(),
    ]);

    $first = $this->dictations->window($this->actor, $this->dictation, 1, concurrentSegments(1));
    $second = $this->dictations->window($this->actor, $this->dictation, 2, concurrentSegments(2));

    expect($busy)->toBe('dictation_busy')
        ->and([$first->lastSeq, $second->lastSeq])->toBe([1, 2])
        ->and($model->prompts())->toHaveCount(2)
        // Druhé okno dostal model s blokem po prvním (druh věty už zná).
        ->and($model->prompts()[1]->system)->toContain('"sentence_kind":"appointment"');
});

it('když zámek vyprší během modelu a mezitím projde jiné okno, výsledek staršího se nezapíše', function () {
    $inner = null;
    FakeModel::swap([
        function () use (&$inner) {
            concurrentLockExpires($this);
            $inner = $this->dictations->window($this->actor, $this->dictation, 2, concurrentSegments(2));

            return DictationReplies::router('item', null);
        },
        DictationReplies::router('appointment', null),
    ]);

    $outer = $this->dictations->window($this->actor, $this->dictation, 3, concurrentSegments(3));

    expect($inner)->toBeInstanceOf(DictationView::class)
        ->and($outer->outcome)->toBe(WindowOutcome::Stale)
        ->and($outer->sentenceKind)->toBe('appointment')
        ->and($outer->lastSeq)->toBe(2)
        ->and(concurrentWindows($this->actor->companyId))->toBe([2]);
});

it('zápis okna s seq, které už přišlo, je stale_window i se správně očekávaným posledním seq', function () {
    $record = fn (int $seq, int $expected) => app(Actions::class)->run($this->actor, new RecordWindow($this->dictation, (string) Str::uuid7(), $seq, $expected, true, WindowOutcome::Unchanged));
    $record(1, 0);

    $again = $record(1, 1);

    expect($again->ok())->toBeFalse()
        ->and($again->rejectionCode('rejected'))->toBe('stale_window')
        ->and(concurrentWindows($this->actor->companyId))->toBe([1]);
});

it('zápis okna nad jiným posledním seq, než okno čekalo, je stale_window a nic nezapíše', function () {
    $record = fn (int $seq, int $expected) => app(Actions::class)->run($this->actor, new RecordWindow($this->dictation, (string) Str::uuid7(), $seq, $expected, true, WindowOutcome::Unchanged));
    $record(2, 0);

    $late = $record(3, 0);

    expect($late->rejectionCode('rejected'))->toBe('stale_window')
        ->and(concurrentWindows($this->actor->companyId))->toBe([2]);
});

it('zápis konce už skončeného diktátu nic nezmění a není odmítnutí', function () {
    $finish = fn (array $questions) => app(Actions::class)->run($this->actor, new FinishDictation($this->dictation, 0, 0, (new Block)->toArray(), [], $questions));
    $finish([]);

    $again = $finish([['slots' => ['who'], 'question' => 'Kdo?', 'options' => []]]);

    expect($again->ok())->toBeTrue()
        ->and($again->data['finished_before'] ?? null)->toBeTrue()
        ->and(CompanyContext::run($this->actor->companyId, fn () => Dictation::query()->findOrFail($this->dictation)->questions))->toBe([]);
});

it('konec, během kterého přibyly segmenty bez posunu seq (okno se selháním modelu), je dictation_changed', function () {
    $actions = app(Actions::class);
    $actions->run($this->actor, new AppendSegments($this->dictation, 1, AppendSegments::segments(concurrentSegments(1))));

    $finish = $actions->run($this->actor, new FinishDictation($this->dictation, 0, 0, (new Block)->toArray(), [], []));

    expect($finish->rejectionCode('rejected'))->toBe('dictation_changed')
        ->and(CompanyContext::run($this->actor->companyId, fn () => Dictation::query()->findOrFail($this->dictation)->finished()))->toBeFalse();
});

it('okno ani konec během finálního průchodu nedostanou zámek', function () {
    [$window, $finish] = [null, null];
    FakeModel::swap([
        DictationReplies::router('appointment', null),
        function () use (&$window, &$finish) {
            $window = concurrentRejection(fn () => $this->impatient->window($this->actor, $this->dictation, 2, concurrentSegments(2)));
            $finish = concurrentRejection(fn () => $this->impatient->finish($this->actor, $this->dictation));

            return DictationReplies::appointment();
        },
    ]);
    $this->dictations->window($this->actor, $this->dictation, 1, concurrentSegments(1));

    $finished = $this->dictations->finish($this->actor, $this->dictation);

    expect([$window, $finish])->toBe(['dictation_busy', 'dictation_busy'])
        ->and($finished->finished)->toBeTrue()
        ->and(concurrentWindows($this->actor->companyId))->toBe([1]);
});

it('souběžný konec (opakování z gateway) vrátí stav skončeného diktátu, ne odmítnutí', function () {
    $inner = null;
    FakeModel::swap([
        DictationReplies::router('appointment', null),
        function () use (&$inner) {
            concurrentLockExpires($this);
            $inner = $this->dictations->finish($this->actor, $this->dictation);

            return DictationReplies::appointment(['changes' => [['slot' => 'about', 'value' => DictationReplies::about('pozdě')]]]);
        },
        DictationReplies::appointment(['changes' => [['slot' => 'about', 'value' => DictationReplies::about('koupelna')]]]),
    ]);
    $this->dictations->window($this->actor, $this->dictation, 1, concurrentSegments(1));

    $outer = $this->dictations->finish($this->actor, $this->dictation);

    expect($inner->finished)->toBeTrue()
        ->and($outer->finished)->toBeTrue()
        ->and($outer->slots)->toEqual($inner->slots)
        ->and($outer->slots[0]->value?->data)->toBe(DictationReplies::about('koupelna'));
});

it('konec, během kterého po vypršení zámku přišlo okno, nic nezapíše a odmítne dictation_changed', function () {
    $this->travelTo('2026-11-09 08:00:00');
    $dictation = $this->dictations->start($this->actor, (string) Str::uuid7())->id;
    $this->travelTo('2026-11-09 08:03:00');
    $this->dictations->window($this->actor, $dictation, 1, concurrentSegments(1));
    $this->dictation = $dictation;
    FakeModel::swap([
        DictationReplies::router('appointment', null),
        function () {
            concurrentLockExpires($this);
            $this->dictations->window($this->actor, $this->dictation, 2, concurrentSegments(2));

            return DictationReplies::appointment();
        },
    ]);

    $rejection = concurrentRejection(fn () => $this->dictations->finish($this->actor, $this->dictation));

    expect($rejection)->toBe('dictation_changed')
        ->and(CompanyContext::run($this->actor->companyId, fn () => Dictation::query()->findOrFail($this->dictation)->finished()))->toBeFalse();
});

it('diktát firmy A v kontextu firmy B není (RLS)', function () {
    $other = Companies::create('Novák instalace');

    expect(CompanyContext::run($this->actor->companyId, fn () => Dictation::query()->count()))->toBe(1)
        ->and(CompanyContext::run($other->id, fn () => Dictation::query()->count()))->toBe(0);
});
