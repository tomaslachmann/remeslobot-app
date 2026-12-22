<?php

namespace App\Domain\Exports\Parts\Appointments;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentDay;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\Visits\VisitsRecordKind;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Collection;

/**
 * Termíny všech členů firmy v každém stavu, i nabídnuté a zrušené (#1621), `appointments.json`. Druh záznamu `visits`
 * dává jen proběhlé návštěvy jednoho člena, proto tu není zdrojem; adresa termínu je ale tatáž.
 */
final readonly class AppointmentsPart implements ExportPart
{
    public function name(): string
    {
        return 'appointments';
    }

    public function title(): string
    {
        return 'Termíny';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $archive->addText('appointments.json', (new RecordsFile($system))->add(
            fn () => Appointment::query()->with('days'),
            function (Collection $appointments, Timezone $timezone): array {
                $members = TradesmanProfile::accountNames(array_values(array_unique($appointments->map(fn (Appointment $appointment) => $appointment->worker_user_id)->all())));

                return array_values($appointments->map(fn (Appointment $appointment) => [
                    'address' => RecordsFile::address(VisitsRecordKind::NAME, $appointment->id),
                    'kind' => $appointment->kind->value,
                    'state' => $appointment->state->value,
                    'end_reason' => $appointment->end_reason?->value,
                    'proposed_by' => $appointment->proposed_by->value,
                    'job' => RecordsFile::address(JobsRecordKind::NAME, $appointment->job_id),
                    'member' => $members[$appointment->worker_user_id] ?? null,
                    'parts' => array_values($appointment->days->map(fn (AppointmentDay $day) => IsoTimeRange::toFieldsIn($day->during(), $timezone))->all()),
                    'replaces' => RecordsFile::address(VisitsRecordKind::NAME, $appointment->replaces_appointment_id),
                    'created_at' => RecordsFile::instant($appointment->created_at, $timezone),
                ])->all());
            },
        )->json());
    }
}
