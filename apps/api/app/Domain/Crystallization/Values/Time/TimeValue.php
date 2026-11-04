<?php

namespace App\Domain\Crystallization\Values\Time;

use App\Domain\Calendar\AppointmentKind;
use App\Domain\Crystallization\Values\StructuredValue;

/** Čas termínu v pásmu firmy: den, čas a druh termínu (návrh §3.2). */
final readonly class TimeValue extends StructuredValue
{
    public const string NAME = 'time';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return [
            'day' => ['type' => 'string', 'description' => 'den ve tvaru YYYY-MM-DD'],
            'time' => ['type' => 'string', 'description' => 'čas ve tvaru HH:MM, 24hodinový'],
            'appointment_kind' => ['type' => 'string', 'enum' => array_column(AppointmentKind::cases(), 'value')],
        ];
    }
}
