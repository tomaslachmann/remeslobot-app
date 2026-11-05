<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\Recording\ModelCallNotRecorded;
use App\Domain\Ai\Internal\Spending\RecoverCompanySpend;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use App\Domain\Company\Company;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\CistaDatabaze;
use Tests\Support\CompanySpends;
use Tests\Support\Firmy;
use Tests\Support\ModelCallRecords;

/*
 * Zápis útraty není best-effort (#233, ADR 0035): když transakce se záznamem volání selže, útrata
 * se zapíše samostatně z fronty s opakováním a alarmem. Transakci rozbije retence nad 30 dní, kterou
 * databáze odmítne. Fronta je skutečná (`queue_jobs`), joby zpracovává skutečný worker.
 */

uses(CistaDatabaze::class);

/** Volání, jehož transakce se záznamem selže: 2000 µUSD za 1000 vstupních tokenů Sonnetu. */
function callWithFailingTransaction(Company $company): void
{
    config(['ai.model' => 'claude-sonnet-5-5', 'ai.calls.retention_days' => 31]);
    FakeModel::swap([Reply::withText('Dobrý den, pane Nováku', new Usage(inputTokens: 1000))]);
    ModelCallRecords::callFor($company, 'Jsem Jan Novák');
    config(['ai.calls.retention_days' => 30]);
}

function renamingSpendTable(Closure $work): void
{
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('alter table company_spend_days rename to company_spend_days_off');
    try {
        $work();
    } finally {
        $owner->statement('alter table company_spend_days_off rename to company_spend_days');
    }
}

it('selhaná transakce: útrata se samostatně zapíše z fronty a spustí alarm bez obsahu volání', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Exceptions::fake();
    Log::spy();

    callWithFailingTransaction($a);

    expect(ModelCallRecords::all())->toHaveCount(0)
        ->and(CompanySpends::of($a))->toHaveCount(0)
        ->and(CompanySpends::queue()->sole()->queue)->toBe('default')
        ->and(CompanySpends::queue()->sole()->payload)->not->toContain('Nov');
    Exceptions::assertReported(ModelCallNotRecorded::class);
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'dopíše ji fronta')
        && $context['company_id'] === $a->id
        && $context['cost_microusd'] === 2000
        && ! str_contains((string) json_encode($context, JSON_UNESCAPED_UNICODE), 'Nov'));

    CompanySpends::work();

    expect(CompanySpends::costOf($a))->toBe(2000)
        ->and(ModelCallRecords::all())->toHaveCount(0)
        ->and(CompanySpends::queue()->count())->toBe(0);
});

it('job přežije rollback volajícího: zařazuje se mimo jeho transakci', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Exceptions::fake();

    DB::beginTransaction();
    callWithFailingTransaction($a);
    DB::rollBack();

    expect(CompanySpends::queue()->count())->toBe(1);

    CompanySpends::work();

    expect(CompanySpends::costOf($a))->toBe(2000);
});

it('volání tahu bez záznamu selže, ale jeho útrata se zapíše z fronty', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Exceptions::fake();
    config(['ai.model' => 'claude-sonnet-5-5', 'ai.calls.retention_days' => 31]);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);

    expect(fn () => callModelFor($a, new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_TURN)))
        ->toThrow(ModelFailed::class, 'nepodařilo zaznamenat');

    CompanySpends::work();

    expect(CompanySpends::costOf($a))->toBe(2000);
});

it('když zápis z fronty selže, opakuje se po odkladu a útrata se přičte jednou', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Exceptions::fake();
    callWithFailingTransaction($a);

    renamingSpendTable(fn () => CompanySpends::work());

    $job = CompanySpends::queue()->sole();

    expect($job->attempts)->toBe(1)
        ->and($job->available_at)->toBeGreaterThan(now()->getTimestamp());

    CompanySpends::work();

    expect(CompanySpends::costOf($a))->toBe(2000)
        ->and(CompanySpends::queue()->count())->toBe(0);
});

it('job má přesně 6 pokusů s daným odkladem; po posledním alarm s čísly a job zůstane ve failed_jobs', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Exceptions::fake();
    callWithFailingTransaction($a);
    Log::spy();
    $this->freezeTime();

    renamingSpendTable(function () {
        foreach ([10, 60, 300, 900, 3600] as $attempt => $delay) {
            CompanySpends::work();
            $job = CompanySpends::queue()->sole();
            expect([$job->attempts, $job->available_at - now()->getTimestamp()])->toBe([$attempt + 1, $delay]);
        }
        CompanySpends::work();
    });

    expect(CompanySpends::queue()->count())->toBe(0)
        ->and(DB::connection(Connections::OWNER)->table('failed_jobs')->count())->toBe(1)
        ->and(CompanySpends::of($a))->toHaveCount(0);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context) => str_contains($message, 'queue:retry')
        && $context['company_id'] === $a->id
        && $context['cost_microusd'] === 2000);
});

it('když nejde ani do fronty, zůstanou čísla v alarmu a volání nespadne', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Exceptions::fake();
    Log::spy();
    config(['queue.connections.'.RecoverCompanySpend::QUEUE_CONNECTION.'.table' => 'neexistujici_fronta']);

    callWithFailingTransaction($a);

    expect(CompanySpends::queue()->count())->toBe(0);
    Exceptions::assertReported(ModelCallNotRecorded::class);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context) => str_contains($message, 'ani do fronty')
        && $context['company_id'] === $a->id
        && $context['cost_microusd'] === 2000);
});

it('job doručený podruhé útratu nepřičte, ani když mezi doručeními proběhl jiný job', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $first = CompanySpends::job($a, (string) Str::uuid7());

    $first->handle();
    CompanySpends::job($a, (string) Str::uuid7())->handle();
    $first->handle();

    expect(CompanySpends::costOf($a))->toBe(2000)
        ->and(CompanySpends::of($a))->toHaveCount(1);
});

it('commit, který klient vidí jako selhání: job po záznamu útratu nepřičte podruhé', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Exceptions::fake();
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);
    $failed = false;
    // Spojení spadne až po commitu: data v databázi jsou, klient vidí výjimku.
    Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$failed) {
        if ($event->connectionName === Connections::LOG && ! $failed) {
            $failed = true;

            throw new RuntimeException('spojení spadlo při commitu');
        }
    });

    ModelCallRecords::callFor($a);

    expect($failed)->toBeTrue()
        ->and(ModelCallRecords::all())->toHaveCount(1)
        ->and(CompanySpends::costOf($a))->toBe(2000)
        ->and(CompanySpends::queue()->count())->toBe(1);
    Exceptions::assertReported(ModelCallNotRecorded::class);

    CompanySpends::work();

    expect(CompanySpends::costOf($a))->toBe(2000)
        ->and(CompanySpends::queue()->count())->toBe(0);
});

it('selhaný zápis evalu job nezařadí ani alarm nespustí: není to útrata firmy', function () {
    Exceptions::fake();
    Log::spy();
    config(['ai.calls.retention_days' => 31]);
    FakeModel::swap([Reply::withText('eval', new Usage(inputTokens: 1000))]);

    ModelCallRecords::callEval();

    expect(CompanySpends::queue()->count())->toBe(0);
    Exceptions::assertReported(ModelCallNotRecorded::class);
    Log::shouldNotHaveReceived('critical');
});

it('celou cestou přes frontu patří útrata na den firmy, kdy volání proběhlo', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Exceptions::fake();
    // 23:30 UTC 5. 11. je v Praze už 6. 11.; worker běží až po návratu hodin.
    $this->travelTo(CarbonImmutable::parse('2026-11-05 23:30:00', 'UTC'));
    callWithFailingTransaction($a);
    $this->travelBack();

    CompanySpends::work();

    expect(CompanySpends::of($a)->sole()->local_date)->toBe('2026-11-06');
});

it('job po transakci, která se ve skutečnosti commitla, útratu nepřičte podruhé', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);
    ModelCallRecords::callFor($a);

    CompanySpends::job($a, ModelCallRecords::all()->sole()->id)->handle();

    expect(CompanySpends::costOf($a))->toBe(2000);
});

it('job zapíše útratu na den firmy, kdy volání proběhlo, ne kdy doběhl', function () {
    $a = Firmy::vytvor('Hájek podlahy');

    // 23:30 UTC 5. 11. je v Praze už 6. 11.
    CompanySpends::job($a, (string) Str::uuid7(), '2026-11-05T23:30:00+00:00')->handle();

    expect(CompanySpends::of($a)->sole()->local_date)->toBe('2026-11-06');
});

it('job bez viditelné firmy selže, útrata se tiše neztratí', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    $gone = (string) Str::uuid7();

    expect(fn () => (new RecoverCompanySpend($gone, (string) Str::uuid7(), '2026-11-05T12:00:00+00:00', CompanySpends::job($a, (string) Str::uuid7())->spend))->handle())
        ->toThrow(QueryException::class, 'local_date');
});
