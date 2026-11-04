<?php

namespace App\Domain\Crystallization\Values\AppointmentKind;

use App\Domain\Calendar\AppointmentKind;
use App\Domain\Crystallization\Values\StructuredValue;

/** Druh termínu (CONTEXT: Druh termínu): zaměření, nebo práce. */
final readonly class AppointmentKindValue extends StructuredValue
{
    public const string NAME = 'appointment_kind';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return ['value' => ['type' => 'string', 'enum' => array_column(AppointmentKind::cases(), 'value')]];
    }
}
