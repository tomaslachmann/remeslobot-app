<?php

namespace App\Domain\Calendar\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Calendar\Events\CalendarSettingsChanged;
use App\Domain\Company\Company;
use App\Support\Database\TransactionLock;
use App\Support\Time\WorkingHours;
use InvalidArgumentException;
use LogicException;

/** Změna nastavení patří firmě a potvrzuje ji řemeslník. */
final readonly class SetCalendarSettings implements Action
{
    /** @param array<mixed> $workingHours */
    public function __construct(public array $workingHours, public int $surveyMinutes) {}

    public function handle(ActionContext $context): array
    {
        if (! in_array($context->actor->kind, [ActorKind::Tradesman, ActorKind::System], true)) {
            throw new LogicException('Nastavení kalendáře mění jen řemeslník nebo systém.');
        }
        if ($this->surveyMinutes < 1) {
            throw new InvalidArgumentException('Délka zaměření musí být kladný počet minut.');
        }
        $companyId = $context->companyId();
        $company = Company::query()->findOrFail($companyId);
        $week = WorkingHours::fromArray($company->timezone, $this->workingHours)->toArray();
        TransactionLock::acquire('calendar_settings', $companyId);
        $settings = CalendarSettings::query()->first() ?? new CalendarSettings;
        $settings->fill(['working_hours' => $week, 'survey_minutes' => $this->surveyMinutes]);
        $settings->save();
        $context->record(CalendarSettingsChanged::class, $settings->id);

        return ['calendar_settings_id' => $settings->id];
    }
}
