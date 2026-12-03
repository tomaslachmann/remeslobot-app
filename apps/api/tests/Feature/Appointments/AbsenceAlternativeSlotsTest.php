<?php

use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Assistant\Script\Script;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\AppointmentKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;

/*
 * Scénář „řemeslník je nepřítomný do pátku“ (#603, řádek tabulky #28) nad databázovými zdroji
 * přes CompanyCalendar, AlternativeSlots a scénář firmy: Bára nabízí volné časy až po návratu a řekne
 * den návratu. „Teď“ je pondělí 9. 11. 2026 10:00, čas z kalendáře nejdřív úterý 10. 11. 0:00, pracovní doba Po–Pá 8–16.
 */

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

/** @return list<string> první dva nabízené časy zaměření jako místní začátky */
function absenceSlotsOffered(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => array_map(
        fn (TimeRange $slot) => $slot->start->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i'),
        app(AlternativeSlots::class)->of($scene->workerId, AppointmentKind::Survey, Appointments::slot('2026-11-11 09:00')),
    ));
}

it('bez nepřítomnosti nabízí časy hned od nejdřívějšího začátku', function () {
    $scene = Appointments::scene();

    expect(absenceSlotsOffered($scene))->toBe(['2026-11-10 08:00', '2026-11-11 08:00']);
});

it('nepřítomný do pátku: časy až od dne návratu', function () {
    $scene = Appointments::scene();
    $scene->calendarRow('absences', ['state' => 'active', 'during' => '[2026-11-10,2026-11-13)']);

    expect(absenceSlotsOffered($scene))->toBe(['2026-11-13 08:00', '2026-11-16 08:00']);
});

it('obsazení v den návratu posune první čas za obsazení', function () {
    $scene = Appointments::scene();
    $scene->calendarRow('absences', ['state' => 'active', 'during' => '[2026-11-10,2026-11-13)']);
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-13 08:00+01,2026-11-13 10:00+01)']);

    expect(absenceSlotsOffered($scene))->toBe(['2026-11-13 10:00', '2026-11-16 08:00']);
});

it('ukončená nepřítomnost časy neposouvá', function () {
    $scene = Appointments::scene();
    $scene->calendarRow('absences', ['state' => 'ended', 'during' => '[2026-11-10,2026-11-13)', 'version' => 2]);

    expect(absenceSlotsOffered($scene))->toBe(['2026-11-10 08:00', '2026-11-11 08:00']);
});

it('nepřítomný do pátku: scénář firmy z řádku v databázi nabízí čas až od návratu a řekne den návratu', function () {
    $scene = Appointments::scene();
    $scene->calendarRow('absences', ['state' => 'active', 'during' => '[2026-11-09,2026-11-13)']);

    $script = app(Script::class)->for($scene->company->id, $scene->customerId, 'sms', Appointments::at('2026-11-09 10:00'));

    expect($script->slots[0]->data()['starts_at'])->toBe('2026-11-13T08:00:00+01:00')
        ->and($script->topic('return_date')?->content)->toBe([
            'date' => '2026-11-13', 'text' => 'Řemeslník je pryč, zpátky bude: pátek 13. 11.',
        ]);
});

it('firma bez pracovního dne: lhůtu spočítat nejde, takže se nenabízí žádný čas ani okno', function () {
    $scene = Appointments::scene();
    Appointments::ok(CompanyActions::run($scene->company, new SetCalendarSettings([], Appointments::SURVEY_MINUTES, 1)));

    $windows = CompanyContext::run($scene->company->id, fn () => app(AlternativeSlots::class)->windows(
        $scene->workerId, AppointmentKind::Survey, new TimeRange(Appointments::at('2026-11-10 00:00'), Appointments::at('2026-11-17 00:00')), Appointments::at('2026-11-09 10:00'),
    ));

    expect(absenceSlotsOffered($scene))->toBe([])
        ->and($windows)->toBeNull();
});
