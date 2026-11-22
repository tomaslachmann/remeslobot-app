<?php

use App\Domain\Appointments\Actions\ReleaseReturnedHold;
use App\Domain\Assistant\Context\Dossier\Observations\AppointmentChanges\AppointmentChanges;
use App\Domain\Events\CueSubject;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;

/*
 * Termíny ve složce myšlení (#231 část 1a): na koho a do kdy termín čeká a co se s termíny zákazníka stalo. Uvolněný
 * termín v otevřených věcech není, Bára se o něm dozví z postřehů. „Teď“ je pondělí 9. 11. 2026 10:00; čas události
 * dává databáze, proto ho test kontroluje jen u stáří.
 *
 * | Situace | Ve složce |
 * |---|---|
 * | podržení zákazníka čeká na řemeslníka, nabídka řemeslníka na zákazníka | `waiting_for`, `confirm_by`, `hold_extended` |
 * | domluvený termín | bez `waiting_for` a lhůty |
 * | čekající termín bez lhůty na potvrzení | nevznikne (pojistka `appointments_hold_check`), takže čekající termín ve složce lhůtu má vždy |
 * | řemeslník po lhůtě řekl „ještě počkat“ | `hold_extended`, nová lhůta, události v postřezích |
 * | zákazník přes odkaz nabídku odmítl | řádek `appointment.released` s důvodem, aktérem a větou pro řemeslníka; termín mezi otevřenými chybí |
 * | řemeslník nabídne termín nebo zamítne podržení zákazníka | řádek bez věty „Zákazník…“; podržení zákazníka větu má |
 * | domluvený termín, který nejde přečíst (bez dnů) | řádek s větou bez času, složka nespadne |
 * | podržení uvolněné po vráceném přiřazení | řádek uvolnění chybí (Hlídače nebudí) |
 * | tři nabídky na jedné zakázce | zakázka zákazníka se kvůli podnětu čte jednou, ne u každé události |
 * | událost starší než 14 dní | chybí |
 * | složka firmy | část `appointment_changes` nemá |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->room = Dossiers::room($this->scene->company, $this->scene->customerId);
});

/** @return array<string, mixed> termín ve složce místnosti podle ID */
function changesFolderAppointment(Appointments $scene, string $room, string $id): array
{
    $items = Dossiers::of($scene->company, CueSubject::ROOM, $room)['open_items']['appointments'] ?? [];

    return array_values(array_filter($items, fn (array $item) => $item['id'] === $id))[0] ?? [];
}

/** @return list<array<string, mixed>> */
function changesOf(Appointments $scene, string $type, string $id): array
{
    return Dossiers::of($scene->company, $type, $id)['observations'][AppointmentChanges::NAME] ?? [];
}

it('termín, který na někoho čeká, nese stranu, lhůtu a prodloužení; domluvený ne', function () {
    $held = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $offered = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    $agreed = $this->scene->agreed(Appointments::slot('2026-11-13 09:00'));

    $waiting = changesFolderAppointment($this->scene, $this->room, $held);
    $offer = changesFolderAppointment($this->scene, $this->room, $offered);
    $standing = changesFolderAppointment($this->scene, $this->room, $agreed);

    expect($waiting)->toMatchArray(['waiting_for' => 'tradesman', 'hold_extended' => false])
        ->and($waiting['confirm_by'])->toBe('2026-11-10T12:00:00+01:00')
        ->and($offer)->toMatchArray(['waiting_for' => 'customer', 'confirm_by' => '2026-11-10T12:00:00+01:00', 'hold_extended' => false])
        ->and($standing)->not->toHaveKeys(['waiting_for', 'confirm_by', 'hold_extended']);
});

it('čekající termín bez lhůty na potvrzení nevznikne: složka proto u čekajícího termínu lhůtu uvede vždy (mutace #1329)', function () {
    $held = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));

    expect(fn () => DB::connection(Connections::OWNER)->update('update appointments set hold_expires_at = null where id = ?', [$held]))
        ->toThrow(QueryException::class, 'appointments_hold_check')
        ->and(changesFolderAppointment($this->scene, $this->room, $held))->toHaveKey('confirm_by');
});

it('zákazník nabídku odmítl: složka řekne, co se stalo, kdo to udělal a proč, i když termín mezi otevřenými už není', function () {
    $offered = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    Appointments::ok($this->scene->decline($this->scene->customer(), $offered));

    $changes = changesOf($this->scene, CueSubject::ROOM, $this->room);

    expect(changesFolderAppointment($this->scene, $this->room, $offered))->toBe([])
        ->and(array_column($changes, 'event'))->toBe(['appointment.requested', 'appointment.released'])
        ->and($changes[1])->toMatchArray([
            'ref' => AppointmentChanges::REF_KIND.'/'.$offered,
            'by' => 'customer_link',
            'reason' => 'declined',
            'what' => 'Zákazník nabídnutý termín odmítl.',
        ])
        ->and($changes[1]['at'])->toBeString()
        ->and($changes[0]['by'])->toBe('tradesman')
        ->and($changes[0])->not->toHaveKey('what');
});

it('krok řemeslníka větu o zákazníkovi nedostane, krok zákazníka ano (review #1329 S1)', function () {
    $held = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($this->scene->decline($this->scene->tradesman(), $held));

    $changes = changesOf($this->scene, CueSubject::ROOM, $this->room);

    expect(array_map(fn (array $row) => [$row['event'], $row['by'], $row['what'] ?? null], $changes))->toBe([
        ['appointment.requested', 'customer_link', 'Zákazník si vybral termín, čeká na tvoje potvrzení.'],
        ['appointment.released', 'tradesman', null],
    ]);
});

it('termín, který nejde přečíst, složku nezastaví: řádek má větu bez času (review #1344 L5)', function () {
    $id = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    CompanyActions::run($this->scene->company, new RunStatement('delete from appointment_days where appointment_id = ?', [$id]));

    $agreed = array_values(array_filter(changesOf($this->scene, CueSubject::ROOM, $this->room), fn (array $row) => $row['event'] === 'appointment.agreed'));

    expect(array_column($agreed, 'what'))->toBe(['Zákazník potvrdil termín.']);
});

it('podržení uvolněné po vráceném přiřazení ve složce jako uvolnění není (review #1329 L3)', function () {
    $held = $this->scene->held($this->scene->customer(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok(CompanyActions::run($this->scene->company, new ReleaseReturnedHold($held, $this->scene->load($held)->version)));

    expect($this->scene->events('appointment.released'))->toHaveCount(1)
        ->and(array_column(changesOf($this->scene, CueSubject::ROOM, $this->room), 'event'))->toBe(['appointment.requested']);
});

it('subjekt podnětu se ve složce zjišťuje jednou na typ a zakázku, ne u každé události (review #1329 kolo 2, L1)', function () {
    foreach (['2026-11-11 09:00', '2026-11-12 09:00', '2026-11-13 09:00'] as $start) {
        $this->scene->held($this->scene->tradesman(), Appointments::slot($start));
    }
    DB::enableQueryLog();

    $changes = changesOf($this->scene, CueSubject::ROOM, $this->room);
    $lookups = array_filter(DB::getQueryLog(), fn (array $query) => str_starts_with($query['query'], 'select "customer_person_id" from "jobs"'));
    DB::disableQueryLog();

    expect($changes)->toHaveCount(3)
        ->and($lookups)->toHaveCount(1);
});

it('událost starší než 14 dní ve složce není a složka firmy postřehy o termínech nemá', function () {
    $old = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    DB::connection(Connections::OWNER)->update("update domain_events set occurred_at = '2026-10-25 10:00+01' where aggregate_id = ?", [$old]);
    $fresh = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-13 09:00'));

    expect(array_column(changesOf($this->scene, CueSubject::ROOM, $this->room), 'ref'))->toBe([AppointmentChanges::REF_KIND.'/'.$fresh])
        ->and(changesOf($this->scene, CueSubject::COMPANY, $this->scene->company->id))->toBe([]);
});

it('po „ještě počkat“ nese termín prodloužení a novou lhůtu', function () {
    $offered = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    $this->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    Appointments::timers();
    Appointments::ok($this->scene->extend($this->scene->tradesman(), $offered));

    expect(changesFolderAppointment($this->scene, $this->room, $offered))->toMatchArray(['waiting_for' => 'customer', 'hold_extended' => true, 'confirm_by' => '2026-11-11T12:00:00+01:00'])
        ->and(array_column(changesOf($this->scene, CueSubject::ROOM, $this->room), 'event'))->toContain('appointment.unconfirmed', 'appointment.hold_extended');
});
