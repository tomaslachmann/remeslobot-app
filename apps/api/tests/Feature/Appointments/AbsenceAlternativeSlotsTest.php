<?php

use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Membership;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;

/*
 * Scénář „řemeslník je nepřítomný do pátku“ (#603, řádek tabulky #28) nad databázovými zdroji
 * přes CompanyCalendar a AlternativeSlots: Bára nabízí volné časy až po návratu. „Teď“ je pondělí
 * 9. 11. 2026 10:00, lhůta podržení úterý 10. 11. 12:00, pracovní doba Po–Pá 8–16.
 * TODO(#28): větu s datem návratu dodá scénář (PR #563); tady jsou jen nabízené časy.
 */

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

/** @param  array<string, mixed>  $data */
function absenceSlotsRow(Appointments $scene, string $table, array $data): void
{
    $membership = CompanyContext::run($scene->company->id, fn () => Membership::activeFor($scene->workerId)?->id);
    CompanyActions::run($scene->company, new InsertRow($table, [
        'id' => (string) Str::uuid7(), 'company_id' => $scene->company->id, 'membership_id' => $membership, ...$data,
    ]));
}

/** @return list<string> první dva nabízené časy zaměření jako místní začátky */
function absenceSlotsOffered(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => array_map(
        fn (TimeRange $slot) => $slot->start->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i'),
        app(AlternativeSlots::class)->of($scene->workerId, AppointmentKind::Survey, Appointments::slot('2026-11-11 09:00')),
    ));
}

it('bez nepřítomnosti nabízí časy hned od lhůty podržení', function () {
    $scene = Appointments::scene();

    expect(absenceSlotsOffered($scene))->toBe(['2026-11-10 12:00', '2026-11-11 08:00']);
});

it('nepřítomný do pátku: časy až od dne návratu', function () {
    $scene = Appointments::scene();
    absenceSlotsRow($scene, 'absences', ['state' => 'active', 'during' => '[2026-11-10,2026-11-13)']);

    expect(absenceSlotsOffered($scene))->toBe(['2026-11-13 08:00', '2026-11-16 08:00']);
});

it('obsazení v den návratu posune první čas za obsazení', function () {
    $scene = Appointments::scene();
    absenceSlotsRow($scene, 'absences', ['state' => 'active', 'during' => '[2026-11-10,2026-11-13)']);
    absenceSlotsRow($scene, 'busy_times', ['source' => 'said', 'during' => '[2026-11-13 08:00+01,2026-11-13 10:00+01)']);

    expect(absenceSlotsOffered($scene))->toBe(['2026-11-13 10:00', '2026-11-16 08:00']);
});

it('ukončená nepřítomnost časy neposouvá', function () {
    $scene = Appointments::scene();
    absenceSlotsRow($scene, 'absences', ['state' => 'ended', 'during' => '[2026-11-10,2026-11-13)', 'version' => 2]);

    expect(absenceSlotsOffered($scene))->toBe(['2026-11-10 12:00', '2026-11-11 08:00']);
});
