<?php

namespace App\Domain\Appointments\Kinds\Survey;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Kinds\KindRule;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\CalendarSnapshot;

/**
 * Zaměření: jeden úsek v jednom dni. Parťák ho smí nabídnout sám; čas z kalendáře má délku
 * zaměření z nastavení firmy (`CalendarSnapshot::$surveyMinutes`).
 */
final readonly class SurveyRule implements KindRule
{
    public function name(): string
    {
        return AppointmentKind::Survey->value;
    }

    public function kind(): AppointmentKind
    {
        return AppointmentKind::Survey;
    }

    public function assistantMayOffer(): bool
    {
        return true;
    }

    public function validate(array $during): void
    {
        if (count($during) !== 1) {
            throw new Rejection('invalid_times', 'Zaměření je jeden úsek v jednom dni.');
        }
    }

    public function offeredMinutes(CalendarSnapshot $calendar): int
    {
        return $calendar->surveyMinutes->value;
    }
}
