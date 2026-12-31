<?php

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Exports\BuildExport;
use App\Domain\Scheduling\RunActivity;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Memories;
use Tests\Support\Proposals;
use Tests\Support\Rules;
use Tests\Support\Scheduling\ActivityRuns;

/*
 * Příkaz `activities:run-due` a job činnosti (#2533).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | nic není splatné, 100 firem | jeden dotaz (dřív 502 v pracovní den, 1 402 po 19:00) |
 * | dva příkazy naráz | každý řádek jeden job, zamčené druhý přeskočí |
 * | job spadl nebo se ztratil | termín zůstane, znovu za 15 minut; ostatní firmy běží |
 * | činnost vypnutá nebo posunutá mezi výběrem a jobem | nic neproběhne, plán se opraví |
 * | tentýž job podruhé | nic |
 * | výpadek | porada do 2 h, shrnutí do 6 h, jinak další v pořadí (balík drží `MonthlyPackTest`) |
 * | přechod času | porada v místním čase, dvojí hodina jednou |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Queue::fake([BuildExport::class]);
    $this->travelTo(Appointments::at('2026-11-08 12:00'));
    $this->company = Companies::create('Hájek podlahy');
    /** Porady firmy, které vznikly: jejich zdroj, od nejstarší. */
    $this->briefings = fn (?Company $company = null): array => CompanyContext::run(($company ?? $this->company)->id, fn () => AssistantCue::query()->where('kind', CueKind::Clock)->orderBy('due_at')->pluck('source_ref')->all());
    $this->exports = fn (): int => CompanyContext::run($this->company->id, fn () => DB::table('company_exports')->count());
    $this->jobs = fn (): array => Queue::pushed(RunActivity::class)->map(fn (RunActivity $job): string => $job->activity)->all();
});

it('příkaz jde každou minutu na jednom serveru a před buzením podnětů', function () {
    $commands = array_map(fn (Event $event): string => (string) $event->command, app(Schedule::class)->events());
    $position = fn (string $name): int|string|null => array_find_key($commands, fn (string $command): bool => str_contains($command, $name));
    $event = app(Schedule::class)->events()[$position('activities:run-due')];

    expect([$event->expression, $event->onOneServer, $event->withoutOverlapping])->toBe(['* * * * *', true, true])
        ->and($position('activities:run-due'))->toBeLessThan($position('assistant:cues'));
});

it('když nic není splatné, stojí minuta u sta firem jeden dotaz', function (string $at) {
    foreach (range(1, 99) as $number) {
        Companies::create("Firma {$number}");
    }
    $this->travelTo(Appointments::at($at)->subMinute());
    ActivityRuns::minute();
    ActivityRuns::minute();
    $this->travel(1)->minutes();
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });

    $this->artisan('activities:run-due')->assertSuccessful();

    expect($queries)->toBe(1);
})->with(['v pracovní den dopoledne' => ['2026-11-09 10:00'], 'po devatenácté' => ['2026-11-09 19:30']]);

it('dva příkazy naráz pošlou každou splatnou činnost jednou', function () {
    foreach (range(1, 9) as $number) {
        Companies::create("Firma {$number}");
    }
    app(EventConsumers::class)->run();
    $script = <<<'PHP'
        config(['queue.default' => 'database']);
        Illuminate\Support\Carbon::setTestNow($argv[1]);
        exit(Illuminate\Support\Facades\Artisan::call('activities:run-due'));
        PHP;
    $at = Appointments::at('2026-11-09 07:00')->toIso8601ZuluString();

    $processes = [AppProcess::start($script, [$at]), AppProcess::start($script, [$at])];
    foreach ($processes as $process) {
        assert($process instanceof Process);
        expect($process->wait())->toBe(0, AppProcess::output($process));
    }

    expect(DB::table('queue_jobs')->where('payload', 'like', '%RunActivity%')->count())->toBe(10);
});

it('splatných víc, než se vejde do jedné dávky, vybere příkaz najednou a každý jednou', function () {
    Queue::fake([RunActivity::class]);
    DB::connection(Connections::OWNER)->insert(<<<'SQL'
        insert into scheduled_activities (id, company_id, activity, scheduled_for, run_at)
        select gen_random_uuid(), ?, 'x_' || translate(n::text, '0123456789', 'abcdefghij'), '2026-11-08', ? from generate_series(1, 1001) n
        SQL, [$this->company->id, now()->subMinute()]);

    $this->artisan('activities:run-due')->assertSuccessful();
    expect(($this->jobs)())->toHaveCount(1001)->and(array_unique(($this->jobs)()))->toHaveCount(1001);

    $this->artisan('activities:run-due')->assertSuccessful();
    expect(($this->jobs)())->toHaveCount(1001);
});

it('druhý job téže činnosti počká, až první řádek pustí', function () {
    app(EventConsumers::class)->run();
    $owner = DB::connection(Connections::OWNER);
    $script = <<<'PHP'
        Illuminate\Support\Facades\DB::statement("select set_config('application_name', 'activity-lock', false)");
        Carbon\CarbonImmutable::setTestNow($argv[2]);
        Illuminate\Support\Carbon::setTestNow($argv[2]);
        app(App\Domain\Scheduling\ActivityPlanner::class)->run($argv[1], 'briefing');
        PHP;

    $owner->beginTransaction();
    try {
        $owner->select('select id from scheduled_activities where company_id = ? for update', [$this->company->id]);
        // Na poradu ještě není čas: job by jinak čekal až na zápisu, tady čeká už při čtení řádku.
        $process = AppProcess::start($script, [$this->company->id, now()->toIso8601ZuluString()]);
        AppProcess::waitUntilBlocked('activity-lock', 1, [$process]);
    } finally {
        $owner->commit();
    }

    expect($process->wait())->toBe(0, AppProcess::output($process));
});

it('porada, kterou akce odmítne, se zkusí až za čtvrt hodiny, ne každou minutu', function () {
    app(EventConsumers::class)->run();
    $refusals = 0;
    DB::listen(function (QueryExecuted $query) use (&$refusals): void {
        if (str_starts_with($query->sql, 'insert into "assistant_cues"')) {
            $refusals++;
            throw new Rejection('test_refusal', 'Teď ne.');
        }
    });

    foreach (['07:00', '07:01', '07:14'] as $minute) {
        $this->travelTo(Appointments::at("2026-11-09 {$minute}"));
        $this->artisan('activities:run-due')->assertSuccessful();
    }
    expect($refusals)->toBe(1);

    $this->travelTo(Appointments::at('2026-11-09 07:15'));
    $this->artisan('activities:run-due')->assertSuccessful();
    expect($refusals)->toBe(2)->and(($this->briefings)())->toBe([]);
});

it('řádky, které právě vybírá jiný příkaz, druhý přeskočí a nečeká na ně', function () {
    $other = Companies::create('Novák instalace');
    app(EventConsumers::class)->run();
    $take = fn (string $connection, int $rows): array => array_column(DB::connection($connection)->select(
        'select company_id from scheduled_activities_take(?, ?, ?)', [Appointments::at('2026-11-09 07:00'), Appointments::at('2026-11-09 07:15'), $rows]), 'company_id');

    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    try {
        $first = $take(Connections::OWNER, 1);
        DB::statement("set lock_timeout = '2s'");
        $second = $take(Connections::APP, 500);
    } finally {
        DB::statement('reset lock_timeout');
        $owner->commit();
    }

    expect($first)->toHaveCount(1)->and($second)->toHaveCount(1)
        ->and([...$first, ...$second])->toEqualCanonicalizing([$this->company->id, $other->id])
        ->and($take(Connections::APP, 500))->toBe([]);
});

it('job, který spadne, nic nezapíše, ostatním firmám nepřekáží a za čtvrt hodiny se zkusí znovu', function () {
    $other = Companies::create('Novák instalace');
    app(EventConsumers::class)->run();
    Exceptions::fake();
    $broken = false;
    DB::listen(function (QueryExecuted $query) use (&$broken): void {
        if (! $broken && str_starts_with($query->sql, 'insert into "assistant_cues"')) {
            $broken = true;
            throw new RuntimeException('Databáze neodpovídá.');
        }
    });

    $this->travelTo(Appointments::at('2026-11-09 07:00'));
    $this->artisan('activities:run-due')->assertFailed();
    $created = [($this->briefings)(), ($this->briefings)($other)];
    expect($created)->toEqualCanonicalizing([[], ['briefing:morning:2026-11-09']]);
    [$failed, $done] = $created[0] === [] ? [$this->company, $other] : [$other, $this->company];
    expect(ActivityRuns::planned($failed)['briefing'])->toBe(['2026-11-09', '2026-11-09T07:15:00+01:00'])
        ->and(ActivityRuns::planned($done)['briefing'])->toBe(['2026-11-09', '2026-11-09T18:00:00+01:00']);

    $this->travelTo(Appointments::at('2026-11-09 07:14'));
    ActivityRuns::minute();
    expect(($this->briefings)($failed))->toBe([]);

    $this->travelTo(Appointments::at('2026-11-09 07:15'));
    ActivityRuns::minute();
    expect(($this->briefings)($failed))->toBe(['briefing:morning:2026-11-09']);
});

it('činnost vypnutá mezi výběrem a jobem neproběhne a z plánu zmizí', function () {
    Proposals::tradesman($this->company);
    Rules::activity($this->company, true);
    AccountantPacks::cost($this->company);
    app(EventConsumers::class)->run();
    Queue::fake([BuildExport::class, RunActivity::class]);
    $this->artisan('activities:run-due')->assertSuccessful();
    expect(($this->jobs)())->toBe(['accountant_pack']);
    $this->travel(1)->minutes();

    // Událost o vypnutí konzument ještě nezpracoval: rozhodne dohoda, kterou si job přečte sám.
    Rules::activity($this->company, false);
    app()->call([new RunActivity($this->company->id, 'accountant_pack'), 'handle']);

    expect(($this->exports)())->toBe(0)
        ->and(ActivityRuns::planned($this->company))->not->toHaveKey('accountant_pack');
});

it('porada posunutá mezi výběrem a jobem počká na nový čas; druhý job za totéž období nic nepřidá', function () {
    app(EventConsumers::class)->run();
    Queue::fake([RunActivity::class]);
    $run = fn () => app()->call([new RunActivity($this->company->id, 'briefing'), 'handle']);
    $this->travelTo(Appointments::at('2026-11-09 07:00'));
    $this->artisan('activities:run-due')->assertSuccessful();
    expect(($this->jobs)())->toBe(['briefing']);
    Rules::id(Rules::agree($this->company, 'briefing_time', 'company', null, Rules::COMPOSED, ['morning' => '08:30', 'evening' => '18:00']));

    $run();
    expect(($this->briefings)())->toBe([])
        ->and(ActivityRuns::planned($this->company)['briefing'])->toBe(['2026-11-09', '2026-11-09T08:30:00+01:00']);

    $this->travelTo(Appointments::at('2026-11-09 08:30'));
    $run();
    $run();
    expect(($this->briefings)())->toBe(['briefing:morning:2026-11-09'])
        ->and(ActivityRuns::planned($this->company)['briefing'])->toBe(['2026-11-09', '2026-11-09T18:00:00+01:00']);
});

it('po výpadku se porada dožene do dvou hodin, delší výpadek ji přeskočí na nejbližší další', function (string $back, array $created, string $next) {
    app(EventConsumers::class)->run();

    $this->travelTo(Appointments::at($back));
    ActivityRuns::minute();

    expect(($this->briefings)())->toBe($created)
        ->and(ActivityRuns::planned($this->company)['briefing'][1])->toBe($next);
})->with([
    'v devět' => ['2026-11-09 09:00', ['briefing:morning:2026-11-09'], '2026-11-09T18:00:00+01:00'],
    'v poledne' => ['2026-11-09 12:00', [], '2026-11-09T18:00:00+01:00'],
    'třetí den v poledne' => ['2026-11-11 12:00', [], '2026-11-11T18:00:00+01:00'],
]);

it('po výpadku se páteční shrnutí dožene do šesti hodin, pak až za další týden; i bez nových pamětí se naplánuje dál', function (string $back, int $summaries) {
    Rules::activity($this->company, true, 'learned_week');
    Memories::remember($this->company, 'Lepidlo bereme u Nováka.');
    Companies::memberOfBoth($this->company, Companies::create('Novák instalace'));
    app(EventConsumers::class)->run();

    $this->travelTo(Appointments::at($back));
    ActivityRuns::minute();

    expect(CompanyContext::run($this->company->id, fn () => DB::table('domain_events')->where('payload->kind', 'learned_week')->count()))->toBe($summaries)
        ->and(ActivityRuns::planned($this->company)['learned_week'])->toBe(['2026-11-20', '2026-11-20T18:00:00+01:00']);
})->with(['pátek ve 23:59' => ['2026-11-13 23:59', 1], 'v sobotu po půlnoci' => ['2026-11-14 00:01', 0]]);

it('porada, kterou už založilo sloučení podnětů, podruhé nevznikne a plán ji přeskočí', function () {
    $this->travelTo(Appointments::at('2026-11-09 06:00'));
    $morning = CompanyContext::run($this->company->id, fn () => app(Briefings::class)->morning(now()->toImmutable()));
    CompanyActions::run($this->company, $morning);
    app(EventConsumers::class)->run();
    expect(ActivityRuns::planned($this->company)['briefing'][1])->toBe('2026-11-09T18:00:00+01:00');

    $this->travelTo(Appointments::at('2026-11-09 07:00'));
    ActivityRuns::minute();

    expect(($this->briefings)())->toBe(['briefing:morning:2026-11-09']);
});

it('noční porada platí ve svém čase i přes přechod času a dvojí hodina ji nezdvojí', function (string $before, array $minutes, string $ref, string $at) {
    // Oba přechody jsou v neděli; druhá porada je mimo sledované minuty.
    CompanyActions::run($this->company, new SetCalendarSettings([7 => [['08:00', '16:00']]], 60, null));
    Rules::id(Rules::agree($this->company, 'briefing_time', 'company', null, Rules::COMPOSED, ['morning' => '02:30', 'evening' => '20:00']));
    $this->travelTo($before);
    ActivityRuns::minute();
    expect(ActivityRuns::planned($this->company)['briefing'][1])->toBe($at);

    foreach ($minutes as $minute) {
        $this->travelTo($minute);
        ActivityRuns::minute();
    }

    expect(($this->briefings)())->toBe([$ref]);
})->with([
    'jaro: půl třetí neexistuje, platí okamžik přechodu' => ['2027-03-27 12:00Z', ['2027-03-28 01:00Z', '2027-03-28 01:30Z'], 'briefing:morning:2027-03-28', '2027-03-28T03:00:00+02:00'],
    'podzim: půl třetí je dvakrát, porada jednou' => ['2027-10-30 12:00Z', ['2027-10-31 00:30Z', '2027-10-31 01:30Z'], 'briefing:morning:2027-10-31', '2027-10-31T02:30:00+02:00'],
]);

it('ráno po přechodu času drží místní čas porady', function () {
    $this->travelTo('2027-03-26 20:00Z');
    ActivityRuns::minute();

    // Pondělí 29. 3. 2027 je Velikonoční pondělí, porada je až v úterý.
    expect(ActivityRuns::planned($this->company)['briefing'])->toBe(['2027-03-30', '2027-03-30T07:00:00+02:00']);
});
