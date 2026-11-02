<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\Actions\SetMemberWorkingHours;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\AvailabilityKinds\AvailabilityKinds;
use App\Domain\Calendar\AvailabilityKinds\Survey\SurveyAvailability;
use App\Domain\Calendar\AvailabilityKinds\Work\WorkAvailability;
use App\Domain\Calendar\CalendarNotConfigured;
use App\Domain\Calendar\CompanyCalendar;
use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Calendar\Sources\AppointmentSource;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Domain\Calendar\TravelTimes;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Calendar\FakeTravelTimes;
use Tests\Support\Firmy;

function calendarSettingsRange(): TimeRange
{
    return new TimeRange(CarbonImmutable::parse('2026-11-02 08:00 Europe/Prague'), CarbonImmutable::parse('2026-11-02 12:00 Europe/Prague'));
}

function bindCalendarSources(array $appointments = [], array $busy = [], array $absences = []): void
{
    app()->instance(AppointmentSource::class, new class($appointments) implements AppointmentSource
    {
        public function __construct(private array $items) {}

        public function forWorker(string $workerUserId, TimeRange $range): array
        {
            return $this->items;
        }
    });
    app()->instance(BusyTimeSource::class, new class($busy) implements BusyTimeSource
    {
        public function __construct(private array $items) {}

        public function forWorker(string $workerUserId, TimeRange $range): array
        {
            return $this->items;
        }
    });
    app()->instance(AbsenceSource::class, new class($absences) implements AbsenceSource
    {
        public function __construct(private array $items) {}

        public function forWorker(string $workerUserId, TimeRange $range): array
        {
            return $this->items;
        }
    });
}

it('načte nastavení člena a nabídne zaměření bez obsazeného času', function () {
    [$company] = Firmy::dve();
    $worker = Firmy::user();
    Firmy::clen($company, $worker);
    app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    $busy = new TimeRange(CarbonImmutable::parse('2026-11-02 08:30 Europe/Prague'), CarbonImmutable::parse('2026-11-02 09:00 Europe/Prague'));
    bindCalendarSources(busy: [$busy]);
    app()->instance(TravelTimes::class, new FakeTravelTimes);
    $slots = CompanyContext::run($company->id, fn () => app(Availability::class)->slots(app(CompanyCalendar::class)->snapshot($worker->id, calendarSettingsRange()), AppointmentKind::Survey, calendarSettingsRange(), 'test-location'));
    expect(array_map(fn ($slot) => $slot->start->toIso8601String(), $slots))->toBe([
        '2026-11-02T07:00:00+00:00', '2026-11-02T08:00:00+00:00', '2026-11-02T08:30:00+00:00',
    ]);
});

it('nastavení firem neprosakuje a chybějící nastavení má typovaný stav', function () {
    [$a, $b] = Firmy::dve();
    $worker = Firmy::user();
    Firmy::clen($a, $worker);
    Firmy::clen($b, $worker);
    $first = app(Actions::class)->run(Actor::system($a->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    expect(CompanyContext::run($b->id, fn () => app(CompanyCalendar::class)->snapshot($worker->id, calendarSettingsRange())))
        ->toBeInstanceOf(CalendarNotConfigured::class);
    app(Actions::class)->run(Actor::system($b->id), new SetCalendarSettings([1 => [['09:00', '10:00']]], 60, null));
    bindCalendarSources();
    $bSnapshot = CompanyContext::run($b->id, fn () => app(CompanyCalendar::class)->snapshot($worker->id, calendarSettingsRange()));
    expect($bSnapshot->surveyMinutes->value)->toBe(60)
        ->and(CompanyContext::run($b->id, fn () => DB::table('calendar_settings')->where('id', $first->data['calendar_settings_id'])->exists()))->toBeFalse()
        ->and(CompanyContext::run($a->id, fn () => app(CompanyCalendar::class)->snapshot($worker->id, calendarSettingsRange())->surveyMinutes->value))->toBe(30);
});

it('chybějící zdroj nebo výpočet dojezdu nelze tiše nahradit prázdným', function () {
    [$company] = Firmy::dve();
    $worker = Firmy::user();
    Firmy::clen($company, $worker);
    app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    expect(fn () => CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->snapshot($worker->id, calendarSettingsRange())))
        ->toThrow(BindingResolutionException::class)
        ->and(fn () => app(Availability::class))->toThrow(BindingResolutionException::class);
});

it('člen má firemní výchozí dobu, vlastní přepsání i návrat k výchozí', function () {
    [$company, $other] = Firmy::dve();
    $worker = Firmy::user();
    $colleague = Firmy::user();
    $outsider = Firmy::user();
    Firmy::clen($company, $worker);
    Firmy::clen($company, $colleague);
    Firmy::clen($other, $outsider);
    $actor = Actor::system($company->id);
    app(Actions::class)->run($actor, new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    $changed = app(Actions::class)->run(Actor::tradesman($company->id, $worker->id), new SetMemberWorkingHours($worker->id, [1 => [['10:00', '12:00']]], 1));
    bindCalendarSources();
    $read = fn (string $id) => CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->snapshot($id, calendarSettingsRange())->workingHours->toArray());
    expect($changed->data['version'])->toBe(2)
        ->and($read($worker->id))->toBe([1 => [['10:00', '12:00']]])
        ->and($read($colleague->id))->toBe([1 => [['08:00', '10:00']]])
        ->and(fn () => $read($outsider->id))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(Actions::class)->run(Actor::tradesman($company->id, $colleague->id), new SetMemberWorkingHours($worker->id, [], 2)))->toThrow(LogicException::class);
    $reset = app(Actions::class)->run($actor, new SetMemberWorkingHours($worker->id, null, 2));
    expect($reset->data['version'])->toBe(3)->and($read($worker->id))->toBe([1 => [['08:00', '10:00']]]);
});

it('nastavení změní jen oprávněná akce a stejná hodnota nevytvoří událost', function () {
    [$company] = Firmy::dve();
    $command = new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null);
    expect(fn () => app(Actions::class)->run(Actor::assistant($company->id), $command))->toThrow(LogicException::class);
    $first = app(Actions::class)->run(Actor::system($company->id), $command);
    $same = app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, 1));
    $second = app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['09:00', '11:00']]], 45, 1));
    expect($first->data['version'])->toBe(1)->and($same->data['version'])->toBe(1)
        ->and($second->data['calendar_settings_id'])->toBe($first->data['calendar_settings_id'])
        ->and($second->data['version'])->toBe(2)
        ->and(CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'calendar.settings_changed')->count()))->toBe(2);
});

it('chybné nastavení je odmítnutí se záznamem akce', function (array $week, int $minutes, string $code) {
    [$company] = Firmy::dve();
    $result = app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings($week, $minutes, null));
    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe($code)
        ->and(CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('id', $result->invocationId)->value('outcome')))->toBe('rejected')
        ->and(CompanyContext::run($company->id, fn () => DB::table('calendar_settings')->count()))->toBe(0);
})->with([
    'úseky' => [[1 => [['10:00', '08:00']]], 30, 'invalid_working_hours'],
    'délka' => [[1 => [['08:00', '10:00']]], 0, 'invalid_survey_minutes'],
]);

it('druhy termínů jsou v registru', function () {
    $kinds = app(AvailabilityKinds::class);
    expect($kinds->get(AppointmentKind::Survey))->toBeInstanceOf(SurveyAvailability::class)
        ->and($kinds->get(AppointmentKind::Work))->toBeInstanceOf(WorkAvailability::class);
});

it('zastaralá změna nepřepíše novější nastavení', function () {
    [$company] = Firmy::dve();
    $actor = Actor::system($company->id);
    app(Actions::class)->run($actor, new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    $firstDevice = new SetCalendarSettings([1 => [['09:00', '11:00']]], 30, 1);
    $secondDevice = new SetCalendarSettings([1 => [['10:00', '12:00']]], 30, 1);
    app(Actions::class)->run($actor, $firstDevice);
    $stale = app(Actions::class)->run($actor, $secondDevice);
    expect($stale->outcome)->toBe(Outcome::Conflict)
        ->and(CompanyContext::run($company->id, fn () => DB::table('calendar_settings')->value('version')))->toBe(2);
});

it('zdroje se dotazují na konkrétního člena v kontextu jeho firmy', function () {
    [$company] = Firmy::dve();
    $first = Firmy::user();
    $second = Firmy::user();
    Firmy::clen($company, $first);
    Firmy::clen($company, $second);
    app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    bindCalendarSources();
    $source = new class($first->id) implements BusyTimeSource
    {
        public array $calls = [];

        public function __construct(private string $first) {}

        public function forWorker(string $workerUserId, TimeRange $range): array
        {
            $this->calls[] = [$workerUserId, CompanyContext::active()];

            return $workerUserId === $this->first ? [$range] : [];
        }
    };
    app()->instance(BusyTimeSource::class, $source);
    $firstSnapshot = CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->snapshot($first->id, calendarSettingsRange()));
    $secondSnapshot = CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->snapshot($second->id, calendarSettingsRange()));
    expect($firstSnapshot->busyTimes)->toHaveCount(1)->and($secondSnapshot->busyTimes)->toBe([])
        ->and($source->calls)->toBe([[$first->id, $company->id], [$second->id, $company->id]]);
});

it('každý chybějící zdroj znemožní sestavení kalendáře', function (string $missing) {
    [$company] = Firmy::dve();
    $worker = Firmy::user();
    Firmy::clen($company, $worker);
    app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    bindCalendarSources();
    app()->forgetInstance($missing);
    expect(fn () => CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->snapshot($worker->id, calendarSettingsRange())))
        ->toThrow(BindingResolutionException::class);
})->with([AppointmentSource::class, BusyTimeSource::class, AbsenceSource::class]);

it('cizí členství nejde připojit k pracovní době jiné firmy', function () {
    [$a, $b] = Firmy::dve();
    $worker = Firmy::user();
    Firmy::clen($a, $worker);
    $membershipId = CompanyContext::run($a->id, fn () => DB::table('memberships')->where('user_id', $worker->id)->value('id'));
    $insert = new VlozRadek('calendar_member_working_hours', [
        'id' => (string) Str::uuid7(),
        'company_id' => $b->id,
        'membership_id' => $membershipId,
        'working_hours' => '{}',
    ]);
    expect(fn () => app(Actions::class)->run(Actor::system($b->id), $insert))->toThrow(QueryException::class);
});
