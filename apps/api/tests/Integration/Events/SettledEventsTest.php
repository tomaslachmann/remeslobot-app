<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Events\EventLog;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Events\LinkedTestEvent;
use Tests\Support\Events\RecordEvent;
use Tests\Support\Events\RecordTestEvent;
use Tests\Support\Events\TestEvent;
use Tests\Support\Events\TestEvents;
use Tests\Support\Jobs;
use Tests\Support\People;

// Hranici drží souběžná transakce na druhém spojení, proto bez obalující transakce (ADR 0038).
uses(CleanDatabase::class);

beforeEach(fn () => TestEvents::register());

function settledFixture(Company $company): string
{
    app(Actions::class)->run(Actor::system($company->id), new RecordTestEvent(1));
    $id = CompanyContext::run($company->id, fn () => DB::table('domain_events')->orderByDesc('seq')->value('aggregate_id'));

    return is_string($id) ? $id : throw new LogicException('Událost se nezapsala.');
}

it('transakce commitnutá mezi hranicí a čtením čtenáře novější událost pozdrží, po ní ji vrátí', function () {
    $company = Companies::create('Log');
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $owner->scalar('select pg_current_xact_id()');
    $aggregate = settledFixture($company);
    $log = app(EventLog::class);

    // Čtenář čte svou tabulku až po hranici a v tu chvíli se rozpracovaná transakce commitne.
    $during = CompanyContext::run($company->id, fn () => $log->settledAfter(TestEvent::class, function () use ($owner, $aggregate): array {
        $owner->commit();

        return [$aggregate];
    }, [], '0:0', 50));
    expect($during)->toBe([]);

    $after = CompanyContext::run($company->id, fn () => $log->settledAfter(TestEvent::class, fn (): array => [$aggregate], [], '0:0', 50));
    expect($after)->toHaveCount(1)->and($after[0]['aggregate_id'])->toBe($aggregate);

    expect(CompanyContext::run($company->id, fn () => $log->settledAfter(TestEvent::class, fn (): array => [$aggregate], [], $after[0]['position'], 50)))->toBe([]);
});

it('bez agregátů log nečte', function () {
    $company = Companies::create('Log');
    settledFixture($company);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $found = CompanyContext::run($company->id, fn () => app(EventLog::class)->settledAfter(TestEvent::class, fn (): array => [], [], '0:0', 50));

    expect($found)->toBe([])->and(array_filter($queries, fn (string $sql) => str_contains($sql, 'domain_events')))->toBe([]);
});

it('kombinovaný výběr dvou druhů událostí má jedno pořadí a jeden kurzor: nic se neztratí ani nezdvojí', function () {
    $company = Companies::create('Log');
    $jobId = Jobs::create($company, People::create($company, 'Jan Novák', '777123456'));
    $aggregate = (string) Str::uuid7();
    // Pořadí zápisu: test(1), linked, test(2, nevyhovuje výběru), test(1), linked.
    foreach ([[TestEvent::class, ['value' => 1]], [LinkedTestEvent::class, ['job_id' => $jobId]], [TestEvent::class, ['value' => 2]], [TestEvent::class, ['value' => 1]], [LinkedTestEvent::class, ['job_id' => $jobId]]] as [$type, $payload]) {
        Jobs::run($company, new RecordEvent($type, $aggregate, $payload));
    }
    $log = app(EventLog::class);
    $selectors = [['type' => TestEvent::class, 'payload' => ['value' => '1']], ['type' => LinkedTestEvent::class, 'payload' => []]];
    $read = fn (string $after, int $limit) => CompanyContext::run($company->id, fn () => $log->settledAfterAny($selectors, fn (): array => [$aggregate], $after, $limit));

    $all = $read('0:0', 50);
    expect($all)->toHaveCount(4);

    // Stránkování po dvou: druhá stránka navazuje na konec první, dohromady přesně totéž.
    $first = $read('0:0', 2);
    $second = $read($first[1]['position'], 2);
    expect([...$first, ...$second])->toBe($all)->and($read($second[1]['position'], 2))->toBe([]);

    // Stejné `since` podruhé vrátí totéž.
    expect($read('0:0', 2))->toBe($first)->and($read($first[1]['position'], 2))->toBe($second);
});
