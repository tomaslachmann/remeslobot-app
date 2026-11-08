<?php

use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Assistant\Subjects\Job\JobTurnSubject;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Company\Company;
use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Events\MessageReceived;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\CheckConstraints;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Kdo je podnět, říká typ události (`Cueing`): jádro se podle druhu nevětví. Tady přímo proti typům,
 * včetně stavů, na které se v testu přes konzumenta nedá snadno dojít.
 */

/**
 * @param  array<string, mixed>  $payload
 */
function cueOf(Company $company, Cueing $type, array $payload): ?CueSubject
{
    $event = new StoredEvent(
        (string) Str::uuid7(), $company->id, 1, $type->name(), 1, $type->aggregate(), (string) Str::uuid7(), 'system', null,
        (string) Str::uuid7(), CarbonImmutable::now(), LocalDate::fromString('2026-11-09'), $payload,
    );

    return CompanyContext::run($company->id, fn () => $type->cueSubject($event));
}

it('stav zprávy budí jen, když zpráva nedošla nebo se to neví', function (OutboundStatus $status, bool $cues) {
    $a = Companies::create('Hájek podlahy');
    $room = (string) Rooms::sms($a, '+420777123456')->roomId;
    $subject = cueOf($a, new MessageStatusChanged, ['room_id' => $room, 'status' => $status->value]);

    expect($subject?->id)->toBe($cues ? $room : null);
})->with([
    'unknown' => [OutboundStatus::Unknown, true],
    'failed' => [OutboundStatus::Failed, true],
    'withdrawn' => [OutboundStatus::Withdrawn, true],
    'undone' => [OutboundStatus::Undone, true],
    'queued' => [OutboundStatus::Queued, false],
    'dispatching' => [OutboundStatus::Dispatching, false],
    'sent' => [OutboundStatus::Sent, false],
    'delivered' => [OutboundStatus::Delivered, false],
    'read' => [OutboundStatus::Read, false],
]);

it('stav zprávy v místnosti přiřazené člověku míří do jeho místnosti', function () {
    $a = Companies::create('Hájek podlahy');
    $target = (string) Rooms::sms($a, '+420777123456')->roomId;
    $origin = (string) Str::uuid7();
    CompanyActions::run($a, new InsertRow('rooms', ['id' => $origin, 'company_id' => $a->id, 'person_id' => null, 'assigned_room_id' => $target]));

    expect(cueOf($a, new MessageStatusChanged, ['room_id' => $origin, 'status' => 'failed'])?->id)->toBe($target);
});

it('zpráva z místnosti bez člověka (skryté číslo) podnět nezaloží', function () {
    $a = Companies::create('Hájek podlahy');
    $room = (string) Rooms::hiddenCall($a, 'call-1')->roomId;

    expect(cueOf($a, app(MessageReceived::class), ['room_id' => $room, 'channel' => 'phone']))->toBeNull();
});

it('smazaná místnost ani cizí ID konzumenta nezastaví: podnět prostě není', function () {
    [$a, $b] = Companies::two();
    $roomOfB = (string) Rooms::sms($b, '+420777123456')->roomId;

    expect(cueOf($a, app(MessageReceived::class), ['room_id' => $roomOfB, 'channel' => 'sms']))->toBeNull()
        ->and(cueOf($a, new MessageStatusChanged, ['room_id' => $roomOfB, 'status' => 'failed']))->toBeNull();
});

it('termín u zákazníka bez místnosti míří na zakázku, zakázka jiné firmy podnět nezaloží', function () {
    [$a, $b] = Companies::two();
    $withoutRoom = Jobs::create($a, People::create($a, 'Jan Novák', '777123456'));
    $ofOtherCompany = Jobs::create($b, People::create($b, 'Eva Malá', '777123457'));
    $subject = cueOf($a, new AppointmentRequested, ['job_id' => $withoutRoom]);

    expect([$subject?->type, $subject?->id])->toBe(['job', $withoutRoom])
        ->and(cueOf($a, new AppointmentRequested, ['job_id' => $ofOtherCompany]))->toBeNull();
});

it('druh subjektu podnětu je jméno subjektu tahu a CHECK zná všechny druhy', function () {
    expect(CueSubject::ROOM)->toBe(RoomTurnSubject::NAME)
        ->and(CueSubject::JOB)->toBe(JobTurnSubject::NAME)
        ->and(CheckConstraints::values('assistant_cues_subject_type_check'))->toBe(CueSubject::TYPES);
});

it('označené typy události jsou právě ty z #222, #500 a #229', function () {
    $types = array_filter(app(EventTypes::class)->all(), fn ($type) => $type instanceof Cueing);

    expect(array_values(array_map(fn (Cueing $type) => $type->name(), $types)))
        ->toEqualCanonicalizing([
            'appointment.agreed', 'appointment.cancelled', 'appointment.ended', 'appointment.hold_expiring', 'appointment.hold_extended', 'appointment.released', 'appointment.requested', 'appointment.unconfirmed',
            'room.message_received', 'room.message_status_changed',
        ]);
});
