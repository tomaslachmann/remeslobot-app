<?php

namespace App\Domain\Appointments\Timers;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentsServiceProvider;
use App\Domain\Calendar\AppointmentState;
use App\Support\Registry\Named;
use Carbon\CarbonImmutable;

/**
 * Časovač termínu (lhůta, připomínka): modul v podsložce `Timers/<Časovač>` registrovaný pod
 * {@see AppointmentsServiceProvider::TIMERS}. Termín nese jméno dalšího časovače a čas
 * (`timer`, `timer_at`); plánovač (`appointments:timers`) ho v čase provede akcí firmy.
 * Časovač nikdy nerozhoduje za stranu: mlčení neznamená souhlas.
 */
interface Timer extends Named
{
    /** Stav, při jehož vstupu se časovač naplánuje; `null` = jen navazuje na jiný časovač. */
    public function startsIn(): ?AppointmentState;

    /** Kdy přijde na řadu. */
    public function dueAt(Appointment $appointment): CarbonImmutable;

    /**
     * Provede krok v akci nad zamčeným termínem: zapíše změnu, svou událost a naplánuje další
     * časovač (nebo žádný) a posune verzi termínu.
     *
     * @throws Rejection
     */
    public function fire(ActionContext $context, Appointment $appointment): void;
}
