<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Actions\RenameCompany;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Roles;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\Events\LinkedTestEvent;
use Tests\Support\Events\RecordEvent;
use Tests\Support\Events\RecordTestEvent;
use Tests\Support\Events\TestEvent;
use Tests\Support\Events\TestEvents;
use Tests\Support\Jobs;
use Tests\Support\People;

beforeEach(fn () => TestEvents::register());

/**
 * @return list<array<string, mixed>>
 */
function companyEvents(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('domain_events')->orderBy('seq')->get()
        ->map(fn (stdClass $event) => [...(array) $event, 'payload' => json_decode($event->payload, true)])
        ->all());
}

it('když akce selže, nevznikne ani stav, ani událost', function () {
    [$a] = Companies::two();
    $user = Companies::user();
    $before = count(companyEvents($a));
    RecordTestEvent::$during = fn () => Membership::query()->create(['user_id' => $user->id, 'role' => 'member']);

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), new RecordTestEvent(1, fail: true)))
        ->toThrow(RuntimeException::class, 'Akce selhala po zápisu události.');

    expect(companyEvents($a))->toHaveCount($before)
        ->and(CompanyContext::run($a->id, fn () => Membership::query()->count()))->toBe(0);
});

it('konflikt verze nezapíše událost', function () {
    [$a] = Companies::two();
    $before = count(companyEvents($a));

    $result = app(Actions::class)->run(Actor::system($a->id), new RenameCompany('Zastaralé', expectedVersion: 7));

    expect($result->outcome)->toBe(Outcome::Conflict)
        ->and(companyEvents($a))->toHaveCount($before);
});

it('úspěšná akce zapíše událost s původem, dnem firmy a payloadem podle schématu', function () {
    [$a] = Companies::two();
    $user = (string) Str::uuid7();

    $result = app(Actions::class)->run(Actor::tradesman($a->id, $user), new RenameCompany('Hájek a syn', expectedVersion: 1));
    $event = collect(companyEvents($a))->firstWhere('type', 'company.renamed');

    expect($event)->toMatchArray([
        'company_id' => $a->id,
        'schema_version' => 1,
        'aggregate_type' => 'company',
        'aggregate_id' => $a->id,
        'actor_kind' => 'tradesman',
        'actor_id' => $user,
        'causation_id' => $result->invocationId,
        'payload' => ['version' => 2],
        // Feature test běží v jedné transakci, takže `now()` je tentýž okamžik jako při zápisu.
        'local_date' => DB::scalar("select (now() at time zone 'Europe/Prague')::date::text"),
        'tx_id' => DB::scalar('select pg_current_xact_id()::text'),
    ]);
});

it('akce firmy zapisují své události', function () {
    [$a] = Companies::two();
    $user = Companies::user();
    Companies::addMember($a, $user);

    expect(array_map(fn (array $event) => [$event['type'], $event['payload']], companyEvents($a)))->toBe([
        ['company.created', []],
        ['member.added', ['role' => 'owner', 'user_id' => $user->id]],
        ['member.accepted', ['user_id' => $user->id]],
    ]);
});

it('čas, den firmy, transakci i pořadí určuje databáze, ne aplikace', function () {
    [$a] = Companies::two();
    $invocation = companyEvents($a)[0]['causation_id'];

    app(Actions::class)->run(Actor::system($a->id), new InsertRow('domain_events', [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'type' => 'test.happened',
        'schema_version' => 1,
        'aggregate_type' => 'test',
        'aggregate_id' => (string) Str::uuid7(),
        'actor_kind' => 'system',
        'causation_id' => $invocation,
        'payload' => '{"value": 1}',
        'occurred_at' => '2000-01-01 00:00:00+00',
        'local_date' => '2000-01-01',
        'tx_id' => '1',
    ]));
    $event = collect(companyEvents($a))->firstWhere('type', 'test.happened');

    expect($event['local_date'])->not->toBe('2000-01-01')
        ->and($event['occurred_at'])->not->toStartWith('2000')
        ->and($event['tx_id'])->toBe(DB::scalar('select pg_current_xact_id()::text'));

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), new InsertRow('domain_events', [
        'id' => (string) Str::uuid7(), 'company_id' => $a->id, 'seq' => 1, 'type' => 'test.happened', 'schema_version' => 1,
        'aggregate_type' => 'test', 'aggregate_id' => (string) Str::uuid7(), 'actor_kind' => 'system', 'causation_id' => $invocation, 'payload' => '{}',
    ])))->toThrow(QueryException::class, 'cannot insert a non-DEFAULT value into column "seq"');
});

it('čas události má mikrosekundy: událost a záznam ze stejné milisekundy se seřadí správně (#1294)', function () {
    [$a] = Companies::two();
    $aggregate = (string) Str::uuid7();
    Jobs::run($a, new RecordEvent(TestEvent::class, $aggregate, ['value' => 1]));
    $event = CompanyContext::run($a->id, fn () => app(EventLog::class)->latest(TestEvent::class, $aggregate));
    // Feature test běží v jedné transakci: `now()` je přesně okamžik zápisu, i s mikrosekundami.
    $now = CarbonImmutable::parse((string) DB::scalar('select now()'));

    expect($event?->occurredAt->format('Y-m-d H:i:s.u'))->toBe($now->utc()->format('Y-m-d H:i:s.u'))
        ->and($event?->occurredAt->lt($now->addMilliseconds(1)))->toBeTrue()
        ->and($event?->occurredAt->gt($now->subMilliseconds(1)))->toBeTrue();
});

it('firma B nevidí události firmy A a nezapíše událost za ni ani s odkazem na její příkaz', function () {
    [$a, $b] = Companies::two();
    $invocationA = companyEvents($a)[0]['causation_id'];
    $event = fn (string $companyId, string $invocation) => new InsertRow('domain_events', [
        'id' => (string) Str::uuid7(), 'company_id' => $companyId, 'type' => 'test.happened', 'schema_version' => 1,
        'aggregate_type' => 'test', 'aggregate_id' => (string) Str::uuid7(), 'actor_kind' => 'system', 'causation_id' => $invocation, 'payload' => '{}',
    ]);

    expect(array_unique(array_column(companyEvents($b), 'company_id')))->toBe([$b->id])
        ->and(DB::table('domain_events')->count())->toBe(0)
        ->and(fn () => app(Actions::class)->run(Actor::system($b->id), $event($a->id, $invocationA)))->toThrow(QueryException::class)
        // Složený cizí klíč: příkaz firmy A k události firmy B nepatří.
        ->and(fn () => app(Actions::class)->run(Actor::system($b->id), $event($b->id, $invocationA)))->toThrow(QueryException::class, 'foreign key');
});

it('události aplikace nezmění ani nesmaže, ani v akci vlastní firmy: chyba, ne tichá nula', function (string $sql) {
    [$a] = Companies::two();
    $action = new class($sql) implements Action, Free
    {
        public function __construct(public string $sql) {}

        public function handle(ActionContext $context): array
        {
            DB::statement($this->sql);

            return [];
        }
    };

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), $action))->toThrow(QueryException::class, 'permission denied');
})->with([
    'změna' => ["update domain_events set type = 'jine'"],
    'smazání' => ['delete from domain_events'],
    'truncate' => ['truncate domain_events'],
]);

it('aplikace smí do logu jen číst a přidávat', function () {
    $privileges = (array) DB::selectOne(<<<'SQL'
        select has_table_privilege(?, 'domain_events', 'SELECT') as "select",
               has_table_privilege(?, 'domain_events', 'INSERT') as "insert",
               has_table_privilege(?, 'domain_events', 'UPDATE') as "update",
               has_table_privilege(?, 'domain_events', 'DELETE') as "delete",
               has_table_privilege(?, 'domain_events', 'TRUNCATE') as "truncate"
        SQL, array_fill(0, 5, Roles::APP));

    expect(array_keys(array_filter($privileges)))->toBe(['select', 'insert']);
});

it('poslední událost typu nad agregátem: i hromadně je to nejnovější z toho typu, novější jiný typ ji nepřebije', function () {
    [$a] = Companies::two();
    $job = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    [$first, $second, $silent] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
    foreach ([[$first, 1], [$second, 2], [$first, 3], [$second, 4]] as [$aggregate, $value]) {
        Jobs::run($a, new RecordEvent(TestEvent::class, $aggregate, ['value' => $value]));
    }
    // Nad prvním agregátem přijde ještě novější událost jiného typu.
    Jobs::run($a, new RecordEvent(LinkedTestEvent::class, $first, ['job_id' => $job]));
    $log = app(EventLog::class);

    [$many, $one, $none, $nothing] = CompanyContext::run($a->id, fn () => [
        $log->latestOf(TestEvent::class, [$first, $second, $silent]),
        $log->latest(TestEvent::class, $first),
        $log->latest(TestEvent::class, $silent),
        $log->latestOf(TestEvent::class, []),
    ]);

    expect(array_map(fn (StoredEvent $event) => [$event->type, $event->payload], $many))->toEqual([
        $first => ['test.happened', ['value' => 3]],
        $second => ['test.happened', ['value' => 4]],
    ])
        ->and($one?->payload)->toBe(['value' => 3])
        ->and($none)->toBeNull()
        ->and($nothing)->toBe([]);
});
