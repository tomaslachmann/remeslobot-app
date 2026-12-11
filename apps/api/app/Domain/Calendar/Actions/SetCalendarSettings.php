<?php

namespace App\Domain\Calendar\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Calendar\Events\CalendarSettingsChanged;
use App\Domain\Calendar\Internal\CalendarRecords;
use App\Domain\Calendar\InvalidCalendarSettings;
use App\Domain\Calendar\SurveyLength;
use InvalidArgumentException;

/** Firemní nastavení; null očekávaná verze znamená první založení. */
final readonly class SetCalendarSettings implements ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion, WithoutArea
{
    /** @param array<mixed> $workingHours */
    public function __construct(public array $workingHours, public int $surveyMinutes, public ?int $expectedVersion) {}

    /** @throws InvalidCalendarSettings */
    public function handle(ActionContext $context): array
    {
        try {
            $length = new SurveyLength($this->surveyMinutes);
        } catch (InvalidArgumentException) {
            throw InvalidCalendarSettings::surveyLength();
        }
        $companyId = $context->companyId();
        $company = CalendarRecords::company();
        $week = CalendarRecords::week($company->timezone, $this->workingHours);
        $settings = CalendarRecords::lockedSettings($companyId);
        if ($settings === null) {
            if ($this->expectedVersion !== null) {
                throw new ConflictException('Nastavení kalendáře dosud neexistuje.');
            }
            $settings = new CalendarSettings;
            $settings->fill(['working_hours' => $week, 'survey_minutes' => $length->value, 'version' => 1]);
            $settings->save();
        } else {
            if ($this->expectedVersion !== $settings->version) {
                throw new ConflictException('Nastavení kalendáře má jinou verzi.');
            }
            $settings->fill(['working_hours' => $week, 'survey_minutes' => $length->value]);
            if (! $settings->isDirty()) {
                return ['calendar_settings_id' => $settings->id, 'version' => $settings->version];
            }
            AggregateVersion::advance($settings, $settings->version);
            $settings->save();
        }
        $context->record(CalendarSettingsChanged::class, $settings->id, ['version' => $settings->version]);

        return ['calendar_settings_id' => $settings->id, 'version' => $settings->version];
    }
}
