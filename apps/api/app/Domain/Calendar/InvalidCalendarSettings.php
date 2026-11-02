<?php

namespace App\Domain\Calendar;

use App\Domain\Actions\Rejection;

final class InvalidCalendarSettings extends Rejection
{
    public static function surveyLength(): self
    {
        return new self('invalid_survey_minutes', 'Délka zaměření musí být kladný počet minut.');
    }

    public static function workingHours(): self
    {
        return new self('invalid_working_hours', 'Pracovní doba není platná.');
    }
}
