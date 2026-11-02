<?php

namespace App\Domain\Calendar\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\ConflictException;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Calendar\Events\CalendarSettingsChanged;
use App\Domain\Calendar\InvalidCalendarSettings;
use App\Domain\Calendar\SurveyLength;
use App\Domain\Company\Company;
use App\Support\Database\TransactionLock;
use App\Support\Time\WorkingHours;
use InvalidArgumentException;
use LogicException;

/** Firemní nastavení; null očekávaná verze znamená první založení. */
final readonly class SetCalendarSettings implements Action
{
    /** @param array<mixed> $workingHours */
    public function __construct(public array $workingHours, public int $surveyMinutes, public ?int $expectedVersion) {}

    public function handle(ActionContext $context): array
    {
        if (! in_array($context->actor->kind, [ActorKind::Tradesman, ActorKind::System], true)) {
            throw new LogicException('Nastavení kalendáře mění jen řemeslník nebo systém.');
        }
        try {
            $length = new SurveyLength($this->surveyMinutes);
        } catch (InvalidArgumentException) {
            throw InvalidCalendarSettings::surveyLength();
        }
        $companyId = $context->companyId();
        $company = Company::query()->findOrFail($companyId);
        try {
            $week = WorkingHours::fromArray($company->timezone, $this->workingHours)->toArray();
        } catch (InvalidArgumentException) {
            throw InvalidCalendarSettings::workingHours();
        }
        TransactionLock::acquire('calendar_settings', $companyId);
        $settings = CalendarSettings::query()->first();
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
