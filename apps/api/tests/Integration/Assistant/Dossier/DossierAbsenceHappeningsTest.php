<?php

use App\Domain\Actions\Actor;
use App\Domain\Calendar\Actions\RecordAbsence;
use App\Domain\Events\CueSubject;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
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
 * | druhá firma se stejnou nepřítomností, termínem i zprávou | každá složka nese jen svoje |
 * | zpráva před prvním dnem nepřítomnosti | není |
 * | místnost sdílená dvěma zakázkami zákazníka | zprávy jednou, u první zakázky |
 * | strop (10 zakázek, 5 zpráv na místnost, 20 položek) | nejnovější zůstanou, nic nad strop |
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

it('během nepřítomnosti a ve složce zakázky nic není', function () {
    expect(($this->happened)('2026-11-11 10:00'))->toBe([])
        ->and(($this->happened)('2026-11-12 07:00', type: CueSubject::JOB))->toBe([]);
});

it('druhá firma se stejnou nepřítomností, termínem i zprávou: každá složka nese jen svoje', function () {
    Rooms::sms($this->scene->company, null, 'Zpráva první firmy.', roomPersonId: $this->scene->customerId);
    $other = Appointments::scene(phone: '602999888');
    CompanyActions::run($other->company, new RecordAbsence($other->workerId, LocalDate::fromString('2026-11-09'), LocalDate::fromString('2026-11-12')), actor: Actor::tradesman($other->company->id, $other->workerId));
    Appointments::ok($other->decline($other->customer(), $other->held($other->tradesman(), Appointments::slot('2026-11-16 09:00'))));
    Rooms::sms($other->company, null, 'Zpráva druhé firmy.', roomPersonId: $other->customerId);

    $first = ($this->happened)('2026-11-12 07:00');
    $second = ($this->happened)('2026-11-12 07:00', $other);

    expect(array_column($first, 'job_id'))->toContain($this->scene->jobId)->not->toContain($other->jobId)
        ->and(array_column($second, 'job_id'))->toContain($other->jobId)->not->toContain($this->scene->jobId)
        ->and(array_column($first, 'body'))->toContain('Zpráva první firmy.')->not->toContain('Zpráva druhé firmy.')
        ->and(array_column($second, 'body'))->toContain('Zpráva druhé firmy.')->not->toContain('Zpráva první firmy.')
        ->and(array_column($first, 'event'))->toContain('appointment.released')
        ->and(array_column($second, 'event'))->toContain('appointment.released');
});

it('zpráva před prvním dnem nepřítomnosti ve složce není', function () {
    $early = Rooms::sms($this->scene->company, null, 'Stará zpráva před odjezdem.', roomPersonId: $this->scene->customerId);
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $early->messageId)->update(['created_at' => Appointments::at('2026-11-08 12:00')->utc()]);

    $bodies = array_column(array_filter(($this->happened)('2026-11-12 07:00'), fn (array $row) => $row['kind'] === 'message'), 'body');

    expect($bodies)->toContain('Dobrý den, kape mi baterie.')->not->toContain('Stará zpráva před odjezdem.');
});

it('místnost sdílená dvěma zakázkami zákazníka nese zprávy jednou, u první zakázky', function () {
    Jobs::create($this->scene->company, $this->scene->customerId, 'Druhá zakázka');
    Rooms::sms($this->scene->company, null, 'Jedna zpráva pro obě zakázky.', roomPersonId: $this->scene->customerId);

    $messages = array_values(array_filter(($this->happened)('2026-11-12 07:00'), fn (array $row) => $row['kind'] === 'message'));

    expect(array_count_values(array_column($messages, 'body'))['Jedna zpráva pro obě zakázky.'])->toBe(1)
        ->and(array_unique(array_column($messages, 'job_id')))->toBe([$this->scene->jobId]);
});

it('u jedné místnosti nese nejvýš pět nejnovějších zpráv', function () {
    foreach (range(1, 6) as $n) {
        test()->travelTo(Appointments::at('2026-11-09 10:00')->addMinutes($n));
        Rooms::sms($this->scene->company, null, "Zpráva $n.", roomPersonId: $this->scene->customerId);
    }

    $bodies = array_column(array_filter(($this->happened)('2026-11-12 07:00'), fn (array $row) => $row['kind'] === 'message'), 'body');

    expect($bodies)->toHaveCount(5)->toContain('Zpráva 6.')->not->toContain('Zpráva 1.');
});

it('nese nejvýš deset zakázek a nejvýš dvacet nejnovějších položek', function () {
    $last = $this->scene;
    foreach (range(1, 10) as $n) {
        test()->travelTo(Appointments::at('2026-11-09 10:00')->addMinutes($n * 3));
        $last = $this->scene->otherCustomer('602'.(100000 + $n));
        foreach ([1, 2] as $m) {
            Rooms::sms($this->scene->company, null, "Zakázka $n, zpráva $m.", roomPersonId: $last->customerId);
        }
    }

    $rows = ($this->happened)('2026-11-12 07:00');

    expect($rows)->toHaveCount(20)
        ->and(array_column($rows, 'job_id'))->not->toContain($last->jobId)
        ->and(array_column($rows, 'body'))->toContain('Zakázka 9, zpráva 2.');
});
