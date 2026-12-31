<?php

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Exports\BuildExport;
use App\Domain\Scheduling\Consumers\ReplanActivities;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Database\OwnerMigration;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Memories;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;
use Tests\Support\Scheduling\ActivityRuns;

/*
 * Firmy, které existují dřív než plán činností (#2533): migrace je naplánuje a první minuta nic nezdvojí ani nevynechá.
 * Pátek 6. 11. 2026, 18:30: večerní porada, balík za říjen a týdenní shrnutí jedné firmy už proběhly, druhé ne.
 */

uses(CleanDatabase::class);

const PLAN_MIGRATION = '2027_03_06_100000_create_scheduled_activities';

const REPLACED_FUNCTIONS = ['assistant_briefing_companies', 'memories_learned_companies', 'monthly_pack_companies'];

afterEach(function () {
    OwnerMigration::restore();
    Outbound::resetClock();
});

it('stávající firmy naplánuje, vyřízené pozná a zmeškané dožene; vypnutá činnost řádek nedostane', function () {
    Queue::fake([BuildExport::class]);
    Outbound::at('2026-11-02 06:00');
    [$done, $missed, $off] = array_map(Companies::create(...), ['Hájek podlahy', 'Novák instalace', 'Dvořák stavby']);
    foreach ([$done, $missed, $off] as $company) {
        Proposals::tradesman($company);
        Rules::activity($company, $company !== $off);
        Rules::activity($company, true, 'learned_week');
        AccountantPacks::cost($company);
        Memories::remember($company, 'Lepidlo bereme u Nováka.');
    }
    ActivityRuns::plan($done);
    foreach (['2026-11-02 07:00', '2026-11-06 18:00'] as $at) {
        Outbound::at($at);
        $this->artisan('activities:run-due')->assertSuccessful();
    }
    Outbound::at('2026-11-06 18:30');
    // Balíky, dnešní porady a kolik týdenních shrnutí má každý člen, který nějaké má.
    $state = fn (): array => array_map(fn ($company): array => CompanyContext::run($company->id, fn (): array => [
        DB::table('company_exports')->count(),
        AssistantCue::query()->where('kind', CueKind::Clock)->where('local_date', '2026-11-06')->count(),
        DB::table('domain_events')->where('type', 'conversation_entry.added')->where('payload->kind', 'learned_week')->pluck('payload')->countBy(fn (string $payload): string => json_decode($payload)->user_id)->unique()->values()->all(),
    ]), [$done, $missed, $off]);
    expect($state())->toBe([[1, 1, [1]], [0, 0, []], [0, 0, []]]);

    OwnerMigration::down(PLAN_MIGRATION);
    OwnerMigration::up(PLAN_MIGRATION);
    $this->artisan('activities:run-due')->assertSuccessful();

    $next = ['briefing' => ['2026-11-09', '2026-11-09T07:00:00+01:00'], 'learned_week' => ['2026-11-13', '2026-11-13T18:00:00+01:00']];
    $pack = ['accountant_pack' => ['2026-11-01', '2026-12-01T07:00:00+01:00']];
    expect($state())->toBe([[1, 1, [1]], [1, 1, [1]], [0, 1, [1]]])
        ->and(array_map(ActivityRuns::planned(...), [$done, $missed, $off]))->toBe([[...$pack, ...$next], [...$pack, ...$next], $next]);
});

it('kurzor přepočtu začíná dneškem a návrat vrátí tři staré funkce', function () {
    Companies::create('Hájek podlahy');
    $owner = DB::connection(Connections::OWNER);
    $functions = fn (): array => $owner->table('pg_proc')->whereIn('proname', [...REPLACED_FUNCTIONS, 'scheduled_activities_take'])->orderBy('proname')->pluck('proname')->all();

    OwnerMigration::down(PLAN_MIGRATION);
    expect($functions())->toBe(REPLACED_FUNCTIONS);

    OwnerMigration::up(PLAN_MIGRATION);
    expect($functions())->toBe(['scheduled_activities_take'])
        ->and($owner->scalar('select last_tx_id > (select max(tx_id) from domain_events) from event_consumers where name = ?', [ReplanActivities::NAME]))->toBeTrue();
});
