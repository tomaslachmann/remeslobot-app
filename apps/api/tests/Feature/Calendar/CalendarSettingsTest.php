<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\Actions\SetMemberWorkingHours;
use App\Domain\Calendar\Availability;
use App\Domain\Calendar\CalendarNotConfigured;
use App\Domain\Calendar\CompanyCalendar;
use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Calendar\Sources\AppointmentSource;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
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

        public function forMember(string $membershipId, TimeRange $range): array
        {
            return $this->items;
        }
    });
    app()->instance(AbsenceSource::class, new class($absences) implements AbsenceSource
    {
        public function __construct(private array $items) {}

        public function forMember(string $membershipId, TimeRange $range): array
        {
            return $this->items;
        }
    });
}

it('načte nastavení člena a vrátí volná okna bez obsazeného času', function () {
    [$company] = Firmy::dve();
    $worker = Firmy::user();
    Firmy::clen($company, $worker);
    app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    $busy = new TimeRange(CarbonImmutable::parse('2026-11-02 08:30 Europe/Prague'), CarbonImmutable::parse('2026-11-02 09:00 Europe/Prague'));
    bindCalendarSources(busy: [$busy]);
    $slots = CompanyContext::run($company->id, fn () => app(Availability::class)->slots(app(CompanyCalendar::class)->snapshot($worker->id, calendarSettingsRange()), calendarSettingsRange()));
    expect(array_map(fn ($slot) => $slot->start->toIso8601String(), $slots))->toBe([
        '2026-11-02T07:00:00+00:00', '2026-11-02T08:00:00+00:00',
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

it('chybějící zdroj nelze tiše nahradit prázdným', function () {
    [$company] = Firmy::dve();
    $worker = Firmy::user();
    Firmy::clen($company, $worker);
    app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    expect(fn () => CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->snapshot($worker->id, calendarSettingsRange())))
        ->toThrow(BindingResolutionException::class);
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
    $changed = app(Actions::class)->run(Actor::tradesman($company->id, $worker->id), new SetMemberWorkingHours($worker->id, [1 => [['10:00', '12:00']]], null));
    bindCalendarSources();
    $read = fn (string $id) => CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->snapshot($id, calendarSettingsRange())->workingHours->toArray());
    expect($changed->data['version'])->toBe(1)
        ->and($read($worker->id))->toBe([1 => [['10:00', '12:00']]])
        ->and($read($colleague->id))->toBe([1 => [['08:00', '10:00']]])
        ->and(fn () => $read($outsider->id))->toThrow(ModelNotFoundException::class)
        ->and(app(Actions::class)->run(Actor::tradesman($company->id, $colleague->id), new SetMemberWorkingHours($worker->id, [], 2))->data['code'] ?? null)->toBe('own_working_hours_only')
        ->and(app(Actions::class)->run(Actor::assistantFor($company->id, $colleague->id), new SetMemberWorkingHours($worker->id, [], 2))->data['code'] ?? null)->toBe('own_working_hours_only');
    $reset = app(Actions::class)->run($actor, new SetMemberWorkingHours($worker->id, null, 1));
    expect($reset->data['version'])->toBe(2)->and($read($worker->id))->toBe([1 => [['08:00', '10:00']]]);
});

it('nastavení změní jen oprávněná akce a stejná hodnota nevytvoří událost', function () {
    [$company] = Firmy::dve();
    $command = new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null);
    $worker = Firmy::user();
    Firmy::clen($company, $worker);
    // Parťák v rozhovoru se zákazníkem nastavení firmy nemění: třída rizika ho odmítne (#212).
    expect(app(Actions::class)->run(Actor::assistant($company->id), $command)->data['code'] ?? null)->toBe('forbidden_for_customer');
    $first = app(Actions::class)->run(Actor::system($company->id), $command);
    $same = app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, 1));
    $second = app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['09:00', '11:00']]], 45, 1));
    // Parťák za uživatele nastavení změní (zeptat se, dokud nemá povolení, je věc brány).
    $byAssistant = app(Actions::class)->run(Actor::assistantFor($company->id, $worker->id), new SetCalendarSettings([1 => [['10:00', '12:00']]], 45, 2));
    expect($first->data['version'])->toBe(1)->and($same->data['version'])->toBe(1)
        ->and($second->data['calendar_settings_id'])->toBe($first->data['calendar_settings_id'])
        ->and($second->data['version'])->toBe(2)
        ->and($byAssistant->data['version'] ?? null)->toBe(3)
        ->and(CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'calendar.settings_changed')->count()))->toBe(3);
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
    $firstMembership = CompanyContext::run($company->id, fn () => DB::table('memberships')->where('user_id', $first->id)->value('id'));
    $secondMembership = CompanyContext::run($company->id, fn () => DB::table('memberships')->where('user_id', $second->id)->value('id'));
    app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    bindCalendarSources();
    $source = new class($firstMembership) implements BusyTimeSource
    {
        public array $calls = [];

        public function __construct(private string $first) {}

        public function forMember(string $membershipId, TimeRange $range): array
        {
            $this->calls[] = [$membershipId, CompanyContext::active()];

            return $membershipId === $this->first ? [$range] : [];
        }
    };
    app()->instance(BusyTimeSource::class, $source);
    $firstSnapshot = CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->snapshot($first->id, calendarSettingsRange()));
    $secondSnapshot = CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->snapshot($second->id, calendarSettingsRange()));
    expect($firstSnapshot->busyTimes)->toHaveCount(1)->and($secondSnapshot->busyTimes)->toBe([])
        ->and($source->calls)->toBe([[$firstMembership, $company->id], [$secondMembership, $company->id]]);
});

it('každý chybějící zdroj znemožní sestavení kalendáře', function (string $missing) {
    [$company] = Firmy::dve();
    $worker = Firmy::user();
    Firmy::clen($company, $worker);
    app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    bindCalendarSources();
    app()->offsetUnset($missing);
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

it('neplatné ID člena nevyvolá databázovou chybu', function () {
    [$company] = Firmy::dve();
    app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    expect(fn () => CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->snapshot('abc', calendarSettingsRange())))
        ->toThrow(ModelNotFoundException::class);
});

it('vlastní pracovní doba bez firemního základu je odmítnutí, nikoli konflikt verze', function () {
    [$company] = Firmy::dve();
    $worker = Firmy::user();
    Firmy::clen($company, $worker);
    $result = app(Actions::class)->run(Actor::system($company->id), new SetMemberWorkingHours($worker->id, [1 => [['09:00', '10:00']]], 1));
    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe('calendar_not_configured');
});

it('nastavení různých členů a firmy mají nezávislé verze', function () {
    [$company] = Firmy::dve();
    $first = Firmy::user();
    $second = Firmy::user();
    Firmy::clen($company, $first);
    Firmy::clen($company, $second);
    $actor = Actor::system($company->id);
    app(Actions::class)->run($actor, new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    $a = app(Actions::class)->run($actor, new SetMemberWorkingHours($first->id, [1 => [['09:00', '10:00']]], null));
    $b = app(Actions::class)->run($actor, new SetMemberWorkingHours($second->id, [1 => [['10:00', '11:00']]], null));
    $companyUpdate = app(Actions::class)->run($actor, new SetCalendarSettings([1 => [['07:00', '10:00']]], 30, 1));
    $reset = app(Actions::class)->run($actor, new SetMemberWorkingHours($first->id, null, 1));
    $stale = app(Actions::class)->run($actor, new SetMemberWorkingHours($first->id, [1 => [['11:00', '12:00']]], 1));
    $again = app(Actions::class)->run($actor, new SetMemberWorkingHours($first->id, [1 => [['11:00', '12:00']]], 2));
    expect($a->outcome)->toBe(Outcome::Ok)->and($a->data['version'])->toBe(1)
        ->and($b->outcome)->toBe(Outcome::Ok)->and($b->data['version'])->toBe(1)
        ->and($companyUpdate->outcome)->toBe(Outcome::Ok)->and($companyUpdate->data['version'])->toBe(2)
        ->and($reset->data['version'])->toBe(2)->and($stale->outcome)->toBe(Outcome::Conflict)
        ->and($again->data['version'])->toBe(3);
    $event = CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'calendar.member_working_hours_changed')->orderBy('seq')->first());
    $membershipId = CompanyContext::run($company->id, fn () => DB::table('memberships')->where('user_id', $first->id)->value('id'));
    expect(json_decode($event->payload, true)['membership_id'])->toBe($membershipId);
});

it('zdroje dostanou celé místní dny, aby okno přesahující dotaz nevynechalo obsazení', function () {
    [$company] = Firmy::dve();
    $worker = Firmy::user();
    Firmy::clen($company, $worker);
    app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '12:00']]], 60, null));
    bindCalendarSources();
    $source = new class implements BusyTimeSource
    {
        public ?TimeRange $coverage = null;

        public function forMember(string $membershipId, TimeRange $range): array
        {
            $this->coverage = $range;

            return [new TimeRange(CarbonImmutable::parse('2026-11-02 08:00 Europe/Prague'), CarbonImmutable::parse('2026-11-02 08:07 Europe/Prague'))];
        }
    };
    app()->instance(BusyTimeSource::class, $source);
    $range = new TimeRange(CarbonImmutable::parse('2026-11-02 09:13 Europe/Prague'), CarbonImmutable::parse('2026-11-02 10:13 Europe/Prague'));
    $windows = CompanyContext::run($company->id, fn () => app(Availability::class)->slots(app(CompanyCalendar::class)->snapshot($worker->id, $range), $range));
    expect($source->coverage->start->toIso8601String())->toBe('2026-11-01T23:00:00+00:00')
        ->and($source->coverage->end->toIso8601String())->toBe('2026-11-02T23:00:00+00:00')
        ->and($windows)->toHaveCount(1)
        ->and($windows[0]->start->toIso8601String())->toBe('2026-11-02T07:07:00+00:00')
        ->and($windows[0]->end->toIso8601String())->toBe('2026-11-02T11:00:00+00:00');
});

it('rozsah zdrojů zahrnuje celý místní den přes změnu času', function (string $date, string $first, string $last) {
    [$company] = Firmy::dve();
    $worker = Firmy::user();
    Firmy::clen($company, $worker);
    app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([7 => [['08:00', '10:00']]], 30, null));
    bindCalendarSources();
    $range = new TimeRange(CarbonImmutable::parse($date.' 08:30 Europe/Prague'), CarbonImmutable::parse($date.' 09:00 Europe/Prague'));
    $snapshot = CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->snapshot($worker->id, $range));
    expect($snapshot->coverage->start->toIso8601String())->toBe($first)
        ->and($snapshot->coverage->end->toIso8601String())->toBe($last);
})->with([
    'jaro' => ['2027-03-28', '2027-03-27T23:00:00+00:00', '2027-03-28T22:00:00+00:00'],
    'podzim' => ['2026-10-25', '2026-10-24T22:00:00+00:00', '2026-10-25T23:00:00+00:00'],
]);

it('neplatné ID člena odmítne i příkaz pro osobní pracovní dobu', function () {
    [$company] = Firmy::dve();
    expect(fn () => app(Actions::class)->run(Actor::system($company->id), new SetMemberWorkingHours('abc', [], null)))
        ->toThrow(ModelNotFoundException::class);
});

it('zdroj nepřítomností dostane identitu členství téže firmy, ne uživatele', function () {
    [$first, $second] = Firmy::dve();
    $user = Firmy::user();
    Firmy::clen($first, $user);
    Firmy::clen($second, $user);
    foreach ([$first, $second] as $company) {
        app(Actions::class)->run(Actor::system($company->id), new SetCalendarSettings([1 => [['08:00', '10:00']]], 30, null));
    }
    bindCalendarSources();
    $source = new class implements AbsenceSource
    {
        public array $memberships = [];

        public function forMember(string $membershipId, TimeRange $range): array
        {
            $this->memberships[] = $membershipId;

            return [];
        }
    };
    app()->instance(AbsenceSource::class, $source);
    foreach ([$first, $second] as $company) {
        CompanyContext::run($company->id, fn () => app(CompanyCalendar::class)->snapshot($user->id, calendarSettingsRange()));
    }
    $ids = array_map(fn ($company) => CompanyContext::run($company->id, fn () => DB::table('memberships')->where('user_id', $user->id)->value('id')), [$first, $second]);
    expect($source->memberships)->toBe($ids)->and($ids[0])->not->toBe($ids[1]);
});
