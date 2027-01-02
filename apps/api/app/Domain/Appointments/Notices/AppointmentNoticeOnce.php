<?php

namespace App\Domain\Appointments\Notices;

use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Types\Notice\NoticeOnce;
use Closure;

/**
 * Oznámení řemeslníkovi k termínu z konzumenta událostí, jedno na klíč ({@see NoticeOnce}), s větou z toho, kdo a na kdy
 * termín je. Termín, který nejde přečíst, oznámení nedostane. Čte ve firmě volajícího.
 */
final readonly class AppointmentNoticeOnce
{
    public function __construct(private NoticeOnce $notices, private NoticedAppointments $noticed) {}

    /** @param  Closure(NoticedAppointment): string  $text */
    public function raise(string $companyId, string $appointmentId, string $key, About $about, Closure $text): void
    {
        $this->notices->raise($companyId, AppointmentSubject::NAME, $appointmentId, $key, $about, function () use ($appointmentId, $text): ?string {
            $noticed = $this->noticed->of($appointmentId);

            return $noticed === null ? null : $text($noticed);
        });
    }
}
