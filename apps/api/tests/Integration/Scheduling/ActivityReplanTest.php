<?php

use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Scheduling\Actions\PlanActivity;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Rules;
use Tests\Support\Scheduling\ActivityRuns;

/*
 * Plán pravidelných činností se přepočítá z událostí firmy (#2533). 9. 11. 2026 je pondělí, 1. 12. úterý; Praha je UTC+1.
 *
 * | Změna | Porada | Týdenní shrnutí | Měsíční balík |
 * |---|---|---|---|
 * | nová firma bez dohod | příští pracovní den | řádek nemá | řádek nemá |
 * | dohoda o činnosti (i nahrazená a ukončená) | beze změny | řádek vznikne, zmizí | řádek vznikne, zmizí |
 * | dohoda o čase porad | jiný čas | beze změny | jiný čas |
 * | pracovní doba firmy | jiný den, nebo žádný | beze změny | jiný den |
 */

uses(CleanDatabase::class);

const REPLAN_WEEK = ['2026-11-13', '2026-11-13T18:00:00+01:00'];

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-08 12:00'));
    $this->company = Companies::create('Hájek podlahy');
    Rules::activity($this->company, true, 'learned_week');
    $this->planned = function (): array {
        app(EventConsumers::class)->run();

        return ActivityRuns::planned($this->company);
    };
    $this->week = fn (array $days, ?int $version = null) => CompanyActions::run($this->company, new SetCalendarSettings(array_fill_keys($days, [['08:00', '16:00']]), 60, $version));
});

it('nová firma dostane plán z události o založení; činnost bez dohody řádek nemá', function () {
    $new = Companies::create('Novák instalace');
    $briefing = ['briefing' => ['2026-11-09', '2026-11-09T07:00:00+01:00']];

    expect(($this->planned)())->toBe([...$briefing, 'learned_week' => REPLAN_WEEK])
        ->and(ActivityRuns::planned($new))->toBe($briefing);
});

it('dohoda o činnosti řádek balíku založí, vypnutá, nahrazená i ukončená ho smaže a ostatních se nedotkne', function () {
    $others = ($this->planned)();
    $pack = ['2026-11-01', '2026-12-01T07:00:00+01:00'];
    $this->travelTo(Appointments::at('2026-11-15 12:00'));
    $others = [...$others, 'briefing' => ['2026-11-16', '2026-11-16T07:00:00+01:00'], 'learned_week' => ['2026-11-20', '2026-11-20T18:00:00+01:00']];

    Rules::activity($this->company, true);
    expect(($this->planned)())->toBe(['accountant_pack' => $pack, ...$others]);

    $this->travel(1)->minutes();
    Rules::activity($this->company, false);
    expect(($this->planned)())->toBe($others);

    $this->travel(1)->minutes();
    $on = Rules::activity($this->company, true);
    expect(($this->planned)())->toHaveKey('accountant_pack');

    $this->travel(1)->minutes();
    expect(CompanyActions::run($this->company, new EndRule($on), actor: Rules::tradesman($this->company))->ok())->toBeTrue()
        ->and(($this->planned)())->toBe($others);
});

it('dohoda o týdenním shrnutí jeho řádek smaže a zase založí, porady se nedotkne', function () {
    $on = ($this->planned)();

    $this->travel(1)->minutes();
    Rules::activity($this->company, false, 'learned_week');
    expect(($this->planned)())->toBe(['briefing' => $on['briefing']]);

    $this->travel(1)->minutes();
    Rules::activity($this->company, true, 'learned_week');
    expect(($this->planned)())->toBe($on);
});

it('čas porad z dohody posune poradu i balík, týdenní shrnutí ne', function () {
    $this->travelTo(Appointments::at('2026-11-15 12:00'));
    Rules::activity($this->company, true);
    ($this->planned)();

    Rules::id(Rules::agree($this->company, 'briefing_time', 'company', null, 'Ozvi se v šest.', ['morning' => '06:00', 'evening' => '18:00']));

    expect(($this->planned)())->toBe([
        'accountant_pack' => ['2026-11-01', '2026-12-01T06:00:00+01:00'],
        'briefing' => ['2026-11-16', '2026-11-16T06:00:00+01:00'],
        'learned_week' => ['2026-11-20', '2026-11-20T18:00:00+01:00'],
    ]);
});

it('pracovní doba firmy posune poradu i balík na první pracovní den; prázdný týden poradu z plánu vyřadí', function () {
    $this->travelTo(Appointments::at('2026-11-15 12:00'));
    Rules::activity($this->company, true);
    ($this->week)([4]);
    $week = ['learned_week' => ['2026-11-20', '2026-11-20T18:00:00+01:00']];

    expect(($this->planned)())->toBe([
        'accountant_pack' => ['2026-11-01', '2026-12-03T07:00:00+01:00'], 'briefing' => ['2026-11-19', '2026-11-19T07:00:00+01:00'], ...$week,
    ]);

    ($this->week)([], 1);
    expect(($this->planned)())->toBe(['accountant_pack' => ['2026-11-01', '2026-12-01T07:00:00+01:00'], ...$week]);

    ($this->week)([1], 2);
    expect(($this->planned)()['briefing'])->toBe(['2026-11-16', '2026-11-16T07:00:00+01:00']);
});

it('přepočet uprostřed zmeškaného období ho nezahodí: páteční shrnutí se po výpadku dožene', function () {
    ($this->planned)();
    $this->travelTo(Appointments::at('2026-11-13 20:00'));
    Rules::id(Rules::agree($this->company, 'briefing_time', 'company', null, Rules::COMPOSED, ['morning' => '06:00', 'evening' => '18:00']));

    expect(($this->planned)()['learned_week'])->toBe(REPLAN_WEEK);
});

it('přepočet, který nic nezmění, nic nezapíše', function () {
    ($this->planned)();
    $written = fn (): int => CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', PlanActivity::class)->count());
    $before = $written();

    ActivityRuns::plan($this->company);

    expect($before)->toBe(2)->and($written())->toBe(2);
});

it('plán vidí jen svoje firma a výběr splatných vrací jen firmu a činnost', function () {
    $other = Companies::create('Novák instalace');
    Rules::activity($other, true, 'learned_week');
    ($this->planned)();
    $seen = fn (Company $company): array => CompanyContext::run($company->id, fn () => DB::table('scheduled_activities')->pluck('company_id')->unique()->values()->all());

    expect($seen($this->company))->toBe([$this->company->id])
        ->and($seen($other))->toBe([$other->id])
        ->and(DB::table('scheduled_activities')->count())->toBe(0);

    ActivityRuns::plan($other);
    CompanyActions::run($other, new PlanActivity('briefing', null, null));
    expect(array_keys(ActivityRuns::planned($other)))->toBe(['learned_week'])
        ->and(array_keys(ActivityRuns::planned($this->company)))->toBe(['briefing', 'learned_week']);

    DB::connection(Connections::OWNER)->table('scheduled_activities')->update(['run_at' => now()->subMinute()]);
    $taken = DB::select('select * from scheduled_activities_take(?, ?, 1)', [now(), now()->addMinutes(15)]);
    expect($taken)->toHaveCount(1)->and(array_keys((array) $taken[0]))->toBe(['company_id', 'activity']);
});
