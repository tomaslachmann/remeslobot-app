<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\Recording\ModelCall;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\ModelCallRecords;

/*
 * Izolace záznamů volání modelu: aplikace čte a zapisuje jen záznamy firmy v kontextu (RLS),
 * nic nemění ani nemaže; záznamy firmy zmizí s firmou. Všechny záznamy včetně evalů (bez firmy)
 * čte jen retenční role.
 */

uses(CistaDatabaze::class);

it('aplikace čte záznamy hlavním spojením v kontextu firmy: firma B nevidí záznamy A, bez kontextu nevidí žádné', function () {
    [$a, $b] = Firmy::dve();
    FakeModel::swap([Reply::withText('a'), Reply::withText('b'), Reply::withText('eval')]);
    ModelCallRecords::callFor($a, 'dotaz A');
    ModelCallRecords::callFor($b, 'dotaz B');
    ModelCallRecords::callEval('eval');

    $sees = fn (Company $company) => CompanyContext::run($company->id, fn () => ModelCallRecords::questions(ModelCall::query()->get()));

    expect($sees($a))->toBe(['dotaz A'])
        ->and($sees($b))->toBe(['dotaz B'])
        ->and(CompanyContext::run($a->id, fn () => ModelCall::query()->count()))->toBe(1)
        ->and((new ModelCall)->getConnectionName())->toBeNull()
        ->and(ModelCall::query()->count())->toBe(0)
        ->and(ModelCallRecords::all())->toHaveCount(3);
});

it('aplikace zapíše záznam jen za firmu v kontextu, bez kontextu jen bez firmy', function () {
    [$a, $b] = Firmy::dve();
    $log = DB::connection(Connections::LOG);

    expect(fn () => CompanyContext::run($a->id, fn () => $log->table('model_calls')->insert(ModelCallRecords::row($b->id)), Connections::LOG))
        ->toThrow(QueryException::class)
        ->and(fn () => $log->table('model_calls')->insert(ModelCallRecords::row($a->id)))
        ->toThrow(QueryException::class)
        ->and(fn () => CompanyContext::run($a->id, fn () => $log->table('model_calls')->insert(ModelCallRecords::row(null, ['purpose' => Prompt::PURPOSE_EVAL])), Connections::LOG))
        ->toThrow(QueryException::class);

    expect(ModelCallRecords::all())->toHaveCount(0);
});

it('aplikační role záznamy nezmění ani nesmaže, ani ve vlastní firmě: chyba, ne tichá nula', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    FakeModel::swap([Reply::withText('ok')]);
    ModelCallRecords::callFor($a);
    $inContext = fn (Closure $change) => fn () => CompanyContext::run($a->id, fn () => $change(DB::table('model_calls')));

    expect($inContext(fn ($records) => $records->update(['status' => 'failed'])))->toThrow(QueryException::class, 'permission denied')
        ->and($inContext(fn ($records) => $records->delete()))->toThrow(QueryException::class, 'permission denied')
        ->and(ModelCallRecords::all()->sole()->status)->toBe('ok');
});

it('smazání firmy smaže i její záznamy volání, přes RLS i bez práva aplikace mazat log', function () {
    [$a, $b] = Firmy::dve();
    FakeModel::swap([Reply::withText('a'), Reply::withText('b')]);
    ModelCallRecords::callFor($a, 'dotaz A');
    ModelCallRecords::callFor($b, 'dotaz B');

    // Mazání firmy zatím nemá akci (výmaz, ADR 0040). Tady jako uvnitř akce: aplikační role,
    // kontext a příznak akce. Záznamy příkazů firmy mají restrict, mažou se ručně. Události
    // aplikace mazat nesmí vůbec (ADR 0038), tady je maže vlastník jako budoucí výmaz.
    DB::connection(Connections::OWNER)->table('domain_events')->where('company_id', $a->id)->delete();
    CompanyContext::run($a->id, function () use ($a) {
        DB::select("select set_config('app.in_action', ?, true)", [$a->id]);
        DB::table('action_invocations')->delete();
        DB::table('companies')->where('id', $a->id)->delete();
    });

    expect(ModelCallRecords::questions(ModelCallRecords::all()))->toBe(['dotaz B']);
});
