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
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanySpends;
use Tests\Support\ModelCallRecords;

/*
 * Zápis útraty není best-effort (#233, ADR 0035): když transakce se záznamem volání selže, útrata
 * se zapíše samostatně z fronty s opakováním a alarmem. Transakci rozbije retence nad 30 dní, kterou
 * databáze odmítne. Fronta je skutečná (`queue_jobs`), joby zpracovává skutečný worker.
 */

uses(CleanDatabase::class);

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
    $a = Companies::create('Hájek podlahy');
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
    $a = Companies::create('Hájek podlahy');
    Exceptions::fake();

    DB::beginTransaction();
    callWithFailingTransaction($a);
    DB::rollBack();

    expect(CompanySpends::queue()->count())->toBe(1);

    CompanySpends::work();

    expect(CompanySpends::costOf($a))->toBe(2000);
});

it('volání tahu bez záznamu selže, ale jeho útrata se zapíše z fronty', function () {
    $a = Companies::create('Hájek podlahy');
    Exceptions::fake();
    config(['ai.model' => 'claude-sonnet-5-5', 'ai.calls.retention_days' => 31]);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);

    expect(fn () => callModelFor($a, new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_TURN)))
        ->toThrow(ModelFailed::class, 'nepodařilo zaznamenat');

    CompanySpends::work();

    expect(CompanySpends::costOf($a))->toBe(2000);
});

it('útrata dopsaná z fronty zachová režim tahu (#1135)', function () {
    $a = Companies::create('Hájek podlahy');
    Exceptions::fake();
    config(['ai.model' => 'claude-sonnet-5-5', 'ai.calls.retention_days' => 31]);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);

    expect(fn () => callModelFor($a, new Prompt('', [Message::user('Ahoj')], Prompt::PURPOSE_TURN, mode: 'watcher')))
        ->toThrow(ModelFailed::class, 'nepodařilo zaznamenat');

    CompanySpends::work();

    expect(CompanySpends::of($a)->pluck('cost_microusd', 'mode')->all())->toBe(['watcher' => 2000]);
});

it('když zápis z fronty selže, opakuje se po odkladu a útrata se přičte jednou', function () {
    $a = Companies::create('Hájek podlahy');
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
    $a = Companies::create('Hájek podlahy');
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
    $failed = DB::connection(Connections::OWNER)->table('failed_jobs')->sole();
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context) => str_contains($message, "queue:retry {$failed->uuid}`")
        && $context['job_uuid'] === $failed->uuid
        && $context['company_id'] === $a->id
        && $context['cost_microusd'] === 2000
        && $context['failure'] === QueryException::class);

    // Návod z alarmu útratu opravdu dopíše.
    $this->artisan('queue:retry', ['id' => [$failed->uuid]])->assertSuccessful();
    CompanySpends::work();

    expect(CompanySpends::costOf($a))->toBe(2000)
        ->and(DB::connection(Connections::OWNER)->table('failed_jobs')->count())->toBe(0);
});

it('když nejde ani do fronty, je alarm jediná kopie čísel: celý kontext a žádné „dopíše ji fronta“', function () {
    $a = Companies::create('Hájek podlahy');
    Exceptions::fake();
    $alarms = CompanySpends::captureAlarms();
    $this->freezeTime();
    config(['queue.connections.'.RecoverCompanySpend::QUEUE_CONNECTION.'.table' => 'neexistujici_fronta']);

    callWithFailingTransaction($a);

    expect(CompanySpends::queue()->count())->toBe(0)->and($alarms)->toHaveCount(1);
    Exceptions::assertReported(ModelCallNotRecorded::class);
    [$message, $context] = $alarms[0];
    expect($message)->toContain('ani do fronty')->not->toContain('dopíše ji fronta')
        ->and(Str::isUuid($context['call_id']))->toBeTrue()
        ->and(Arr::except($context, 'call_id'))->toBe([
            'company_id' => $a->id,
            'occurred_at' => now()->toIso8601String(),
            'mode' => 'test',
            'cost_microusd' => 2000,
            'estimated' => false,
            'unknown_usage' => false,
            // Třída výjimky, ne její zpráva: ta nese SQL s hodnotami.
            'failure' => QueryException::class,
        ]);
});

it('alarm selhané transakce nese celý kontext a důvod bez obsahu volání', function () {
    $a = Companies::create('Hájek podlahy');
    Exceptions::fake();
    $alarms = CompanySpends::captureAlarms();
    $this->freezeTime();
    config(['ai.model' => 'model-mimo-cenik', 'ai.calls.retention_days' => 31]);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);

    ModelCallRecords::callFor($a);

    expect($alarms)->toHaveCount(2);
    [$message, $context] = $alarms[1];
    expect($message)->toContain('dopíše ji fronta')
        ->and(Str::isUuid($context['call_id']))->toBeTrue()
        ->and(Arr::except($context, 'call_id'))->toBe([
            'company_id' => $a->id,
            'occurred_at' => now()->toIso8601String(),
            'mode' => 'test',
            'cost_microusd' => 2000,
            'estimated' => true,
            'unknown_usage' => false,
            'reason' => 'Volání modelu model-mimo-cenik (test) se nezaznamenalo: 23514.',
        ]);
});

it('neznámá usage se v alarmu pozná', function () {
    $a = Companies::create('Hájek podlahy');
    Exceptions::fake();
    $alarms = CompanySpends::captureAlarms();
    config(['ai.calls.retention_days' => 31]);
    FakeModel::swap([Reply::withText('ok')]);

    ModelCallRecords::callFor($a);

    expect($alarms)->toHaveCount(1)
        ->and($alarms[0][1]['unknown_usage'])->toBeTrue()
        ->and($alarms[0][1]['cost_microusd'])->toBe(0);
});

it('první pokus má odklad: job nepředběhne commit, který ještě běží', function () {
    $a = Companies::create('Hájek podlahy');
    Exceptions::fake();
    $this->freezeTime();

    callWithFailingTransaction($a);

    expect(CompanySpends::queue()->sole()->available_at - now()->getTimestamp())->toBe(10);

    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'default', '--sleep' => 0]);

    expect(CompanySpends::costOf($a))->toBe(0)
        ->and(CompanySpends::queue()->sole()->attempts)->toBe(0);
});

it('job doručený podruhé útratu nepřičte, ani když mezi doručeními proběhl jiný job', function () {
    $a = Companies::create('Hájek podlahy');
    $first = CompanySpends::job($a, (string) Str::uuid7());

    $first->handle();
    CompanySpends::job($a, (string) Str::uuid7())->handle();
    $first->handle();

    expect(CompanySpends::costOf($a))->toBe(2000)
        ->and(CompanySpends::of($a))->toHaveCount(1);
});

it('id se připojí i k existujícímu řádku: po běžném volání job nepřičte podruhé', function (array $order, int $cost) {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);
    ModelCallRecords::callFor($a);
    $jobs = ['A' => CompanySpends::job($a, (string) Str::uuid7()), 'B' => CompanySpends::job($a, (string) Str::uuid7())];

    foreach ($order as $name) {
        $jobs[$name]->handle();
    }

    expect(CompanySpends::costOf($a))->toBe($cost)
        ->and(CompanySpends::of($a))->toHaveCount(1);
})->with([
    'A, A' => [['A', 'A'], 3000],
    'A, B, B' => [['A', 'B', 'B'], 4000],
]);

it('commit, který klient vidí jako selhání: job po záznamu útratu nepřičte podruhé', function () {
    $a = Companies::create('Hájek podlahy');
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
    $a = Companies::create('Hájek podlahy');
    Exceptions::fake();
    // 23:30 UTC 5. 11. je v Praze už 6. 11.; worker běží až po návratu hodin.
    $this->travelTo(CarbonImmutable::parse('2026-11-05 23:30:00', 'UTC'));
    callWithFailingTransaction($a);
    $this->travelBack();

    CompanySpends::work();

    expect(CompanySpends::of($a)->sole()->local_date)->toBe('2026-11-06');
});

it('job po transakci, která se ve skutečnosti commitla, útratu nepřičte podruhé', function () {
    $a = Companies::create('Hájek podlahy');
    config(['ai.model' => 'claude-sonnet-5-5']);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);
    ModelCallRecords::callFor($a);

    CompanySpends::job($a, ModelCallRecords::all()->sole()->id)->handle();

    expect(CompanySpends::costOf($a))->toBe(2000);
});

it('job zapíše útratu na den firmy, kdy volání proběhlo, ne kdy doběhl', function () {
    $a = Companies::create('Hájek podlahy');

    // 23:30 UTC 5. 11. je v Praze už 6. 11.
    CompanySpends::job($a, (string) Str::uuid7(), '2026-11-05T23:30:00+00:00')->handle();

    expect(CompanySpends::of($a)->sole()->local_date)->toBe('2026-11-06');
});

it('job bez viditelné firmy selže, útrata se tiše neztratí', function () {
    $a = Companies::create('Hájek podlahy');
    $gone = (string) Str::uuid7();

    expect(fn () => (new RecoverCompanySpend($gone, (string) Str::uuid7(), '2026-11-05T12:00:00+00:00', CompanySpends::job($a, (string) Str::uuid7())->spend))->handle())
        ->toThrow(QueryException::class, 'local_date');
});
