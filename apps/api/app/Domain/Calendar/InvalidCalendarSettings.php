<?php

namespace App\Domain\Calendar;

use App\Domain\Actions\Rejection;

final class InvalidCalendarSettings extends Rejection
{
    public static function surveyLength(): self
    {
        return new self('invalid_survey_minutes', 'Délka zaměření musí být kladný počet minut.');
    }

    public static function notConfigured(): self
    {
        return new self('calendar_not_configured', 'Firemní kalendář zatím není nastavený.');
    }

    public static function workingHours(?string $reason = null): self
    {
        return new self('invalid_working_hours', 'Pracovní doba není platná'.($reason === null ? '.' : ": {$reason}"));
    }
}
