<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\CompanyCalendar;
use App\Domain\Calendar\SlotKinds;
use App\Domain\Calendar\Survey\Survey;
use App\Domain\Calendar\TimeRange;
use App\Domain\Calendar\Work\Work;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Firmy;

it('načte nastavení své firmy a nabídne konkrétní zaměření bez obsazeného času', function () {
    [$company] = Firmy::dve();
    app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30));
    $range = new TimeRange(CarbonImmutable::parse('2026-11-02 08:00 Europe/Prague'), CarbonImmutable::parse('2026-11-02 10:00 Europe/Prague'));
    $busy = new TimeRange(CarbonImmutable::parse('2026-11-02 08:30 Europe/Prague'), CarbonImmutable::parse('2026-11-02 09:00 Europe/Prague'));
    $slots = CompanyContext::run($company->id, fn () => app(Availability::class)->slots(app(CompanyCalendar::class)->snapshot([], [$busy], []), new Survey, $range));
    expect(array_map(fn ($slot) => $slot->start->toIso8601String(), $slots))->toBe([
        '2026-11-02T07:00:00+00:00', '2026-11-02T08:00:00+00:00', '2026-11-02T08:30:00+00:00',
    ]);
});

it('nastavení firem neprosakuje a při chybějícím nastavení nevymýšlí délku ani pracovní dobu', function () {
    [$a, $b] = Firmy::dve();
    $first = app(Actions::class)->run(Actor::system($a->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30));
    expect(fn () => CompanyContext::run($b->id, fn () => app(CompanyCalendar::class)->snapshot([], [], [])))
        ->toThrow(ModelNotFoundException::class);
    app(Actions::class)->run(Actor::system($b->id), new SetCalendarSettings([1 => [['09:00', '10:00']]], 60));
    $bSnapshot = CompanyContext::run($b->id, fn () => app(CompanyCalendar::class)->snapshot([], [], []));
    expect($bSnapshot->surveyMinutes)->toBe(60)
        ->and(CompanyContext::run($b->id, fn () => DB::table('calendar_settings')->where('id', $first->data['calendar_settings_id'])->exists()))->toBeFalse()
        ->and(CompanyContext::run($a->id, fn () => app(CompanyCalendar::class)->snapshot([], [], [])->surveyMinutes))->toBe(30);
});

it('nastavení změní jen oprávněná akce a zaznamená událost', function () {
    [$company] = Firmy::dve();
    $command = new SetCalendarSettings([1 => [['08:00', '10:00']]], 30);
    expect(fn () => app(Actions::class)->run(Actor::assistant($company->id), $command))->toThrow(LogicException::class);
    $first = app(Actions::class)->run(Actor::system($company->id), $command);
    $second = app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['09:00', '11:00']]], 45));
    expect($second->data['calendar_settings_id'])->toBe($first->data['calendar_settings_id'])
        ->and(CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'calendar.settings_changed')->count()))->toBe(2)
        ->and(CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->snapshot([], [], [])->surveyMinutes))->toBe(45);
});

it('chybné nastavení se neuloží', function () {
    [$company] = Firmy::dve();
    expect(fn () => app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['10:00', '08:00']]], 30)))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 0)))
        ->toThrow(InvalidArgumentException::class)
        ->and(CompanyContext::run($company->id, fn () => DB::table('calendar_settings')->count()))->toBe(0);
});

it('druhy časů jsou v registru a neznámý druh se neodhadne', function () {
    $kinds = app(SlotKinds::class);
    expect($kinds->get('survey'))->toBeInstanceOf(Survey::class)
        ->and($kinds->get('work'))->toBeInstanceOf(Work::class)
        ->and(fn () => $kinds->get('unknown'))->toThrow(InvalidArgumentException::class);
});
