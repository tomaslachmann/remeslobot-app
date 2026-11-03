<?php

namespace App\Domain\Appointments\Kinds;

use App\Domain\Appointments\AppointmentsServiceProvider;
use App\Domain\Calendar\AppointmentKind;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů termínu (pod {@see AppointmentsServiceProvider::KINDS}).
 *
 * @extends NamedRegistry<KindRule>
 */
final class AppointmentKinds extends NamedRegistry
{
    public function of(AppointmentKind $kind): KindRule
    {
        return $this->get($kind->value);
    }

    protected function kind(): string
    {
        return 'Druh termínu';
    }

    protected function type(): string
    {
        return KindRule::class;
    }
}
