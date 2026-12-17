<?php

use App\Domain\Actions\Actor;
use App\Domain\Calendar\Actions\RecordAbsence;
use App\Domain\Events\CueSubject;
use App\Support\Time\LocalDate;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Rooms;

/*
 * Co se stalo za nepřítomnost (#1610): v den návratu nese složka firmy změny termínů a zprávy zákazníků u otevřených zakázek
 * od prvního dne nepřítomnosti (jinak je složka firmy nemá a shrnutí návratu by o zrušeném termínu nevědělo).
 *
 * | Situace | `during_absence` ve složce firmy |
 * |---|---|
 * | den návratu, termín za nepřítomnosti uvolněn | je, s událostí a původcem |
 * | den návratu, zpráva zákazníka za nepřítomnosti | je |
 * | během nepřítomnosti (ne návrat) | není |
 * | ve složce zakázky | není (jen složka firmy) |
 * | druhá firma | nic z cizí firmy |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    test()->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $result = CompanyActions::run($this->scene->company, new RecordAbsence($this->scene->workerId, LocalDate::fromString('2026-11-09'), LocalDate::fromString('2026-11-12')), actor: Actor::tradesman($this->scene->company->id, $this->scene->workerId));
    expect($result->ok())->toBeTrue();
    $offered = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-16 09:00'));
    Appointments::ok($this->scene->decline($this->scene->customer(), $offered));
    $this->happened = fn (string $at, ?Appointments $scene = null, string $type = CueSubject::COMPANY): array => Dossiers::of(($scene ??= $this->scene)->company, $type, $type === CueSubject::JOB ? $scene->jobId : $scene->company->id, Appointments::at($at))['open_items']['during_absence'] ?? [];
});

it('v den návratu nese složka firmy uvolněný termín za nepřítomnosti, i s původcem', function () {
    $rows = ($this->happened)('2026-11-12 07:00');

    expect(array_column($rows, 'event'))->toContain('appointment.released')
        ->and(collect($rows)->firstWhere('event', 'appointment.released'))->toMatchArray(['kind' => 'appointment_change', 'by' => 'customer_link', 'reason' => 'declined', 'job_id' => $this->scene->jobId]);
});

it('v den návratu nese i zprávu zákazníka za nepřítomnosti', function () {
    Rooms::sms($this->scene->company, null, 'Barvu rámů necháme bílou.', roomPersonId: $this->scene->customerId);

    expect(array_column(array_filter(($this->happened)('2026-11-12 07:00'), fn (array $row) => $row['kind'] === 'message'), 'body'))->toContain('Barvu rámů necháme bílou.');
});

it('během nepřítomnosti, ve složce zakázky a ve složce cizí firmy nic není', function () {
    $other = Appointments::scene(phone: '602999888');

    expect(($this->happened)('2026-11-11 10:00'))->toBe([])
        ->and(($this->happened)('2026-11-12 07:00', type: CueSubject::JOB))->toBe([])
        ->and(($this->happened)('2026-11-12 07:00', $other))->toBe([]);
});
