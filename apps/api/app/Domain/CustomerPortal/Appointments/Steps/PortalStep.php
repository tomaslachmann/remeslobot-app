<?php

namespace App\Domain\CustomerPortal\Appointments\Steps;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Support\Registry\Named;

/**
 * Krok s termínem ze stránky portálu (#35): modul pro každý krok, registrovaný v {@see PortalSteps}
 * pod jménem, které nese skryté pole formuláře. Krok volá jen existující akci termínů přes fasádu
 * `Appointments`; jádro portálu se podle kroku nevětví.
 */
interface PortalStep extends Named
{
    /**
     * Provede krok s termínem zakázky odkazu jako aktér z odkazu. `null` = krok u tohoto termínu není
     * (stránka ho nenabízí); stránka pak odpoví jako u neplatného odkazu.
     */
    public function run(Actor $actor, Appointment $appointment, PortalStepInput $input): ?Result;
}
