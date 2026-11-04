<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\FakeModel;
use App\Domain\Dictation\Dictation;
use App\Domain\Dictation\DictationLock;
use App\Domain\Dictation\Dictations;
use App\Domain\Dictation\Windows\IncomingSegment;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\CistaDatabaze;
use Tests\Support\Dictation\DictationReplies;
use Tests\Support\Firmy;

/*
 * Okna jednoho diktátu se zpracují sériově (#268, návrh §3.1): okno, které přijde, zatímco
 * předchozí čeká na model, model nedostane se starým blokem. Se skutečným commitem, protože
 * zámek diktátu je ve sdílené databázové cache.
 */

uses(CistaDatabaze::class);

/** @return list<IncomingSegment> */
function concurrentSegments(int $count): array
{
    return array_map(fn (int $i) => new IncomingSegment("s{$i}", "část {$i}", $i * 1000, $i * 1000 + 900), range(1, $count));
}

it('okno, které přijde během zpracování předchozího, nedostane zámek a model ho nezpracuje souběžně', function () {
    $company = Firmy::vytvor('Hájek podlahy');
    $user = Firmy::user();
    Firmy::clen($company, $user);
    $actor = Actor::tradesman($company->id, $user->id);
    $dictations = app(Dictations::class);
    $id = $dictations->start($actor, (string) Str::uuid7())->id;
    $impatient = app()->make(Dictations::class, ['lock' => new DictationLock(0)]);
    $busy = null;
    $model = FakeModel::swap([
        function () use ($impatient, $actor, $id, &$busy) {
            try {
                $impatient->window($actor, $id, 2, concurrentSegments(2));
            } catch (Rejection $rejection) {
                $busy = $rejection->reasonCode;
            }

            return DictationReplies::router('appointment', null);
        },
        DictationReplies::appointment(),
    ]);

    $first = $dictations->window($actor, $id, 1, concurrentSegments(1));
    $second = $dictations->window($actor, $id, 2, concurrentSegments(2));

    expect($busy)->toBe('dictation_busy')
        ->and($first->lastSeq)->toBe(1)
        ->and($second->lastSeq)->toBe(2)
        ->and($model->prompts())->toHaveCount(2)
        // Druhé okno dostal model s blokem po prvním (druh věty už zná).
        ->and($model->prompts()[1]->system)->toContain('"sentence_kind":"appointment"');
});

it('diktát firmy A v kontextu firmy B není (RLS)', function () {
    [$a, $b] = Firmy::dve();
    $user = Firmy::memberOfBoth($a, $b);
    app(Dictations::class)->start(Actor::tradesman($a->id, $user->id), (string) Str::uuid7());

    expect(CompanyContext::run($a->id, fn () => Dictation::query()->count()))->toBe(1)
        ->and(CompanyContext::run($b->id, fn () => Dictation::query()->count()))->toBe(0);
});
