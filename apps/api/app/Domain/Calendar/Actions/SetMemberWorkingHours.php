<?php

namespace App\Domain\Calendar\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\ConflictException;
use App\Domain\Calendar\CalendarMemberWorkingHours;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Calendar\Events\CalendarSettingsChanged;
use App\Domain\Calendar\InvalidCalendarSettings;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Company\MembershipState;
use App\Support\Database\TransactionLock;
use App\Support\Time\WorkingHours;
use InvalidArgumentException;
use LogicException;

/** Vlastní doba nahrazuje firemní; null obnoví firemní výchozí dobu. */
final readonly class SetMemberWorkingHours implements Action
{
    /** @param array<mixed>|null $workingHours */
    public function __construct(public string $workerUserId, public ?array $workingHours, public int $expectedVersion) {}

    public function handle(ActionContext $context): array
    {
        $actor = $context->actor;
        if ($actor->kind !== ActorKind::System && ($actor->kind !== ActorKind::Tradesman || strtolower($actor->id ?? '') !== strtolower($this->workerUserId))) {
            throw new LogicException('Vlastní pracovní dobu mění člen pouze sám sobě.');
        }
        $companyId = $context->companyId();
        $company = Company::query()->findOrFail($companyId);
        $member = Membership::query()->where('user_id', $this->workerUserId)->where('state', MembershipState::Active->value)->firstOrFail();
        try {
            $week = $this->workingHours === null ? null : WorkingHours::fromArray($company->timezone, $this->workingHours)->toArray();
        } catch (InvalidArgumentException) {
            throw InvalidCalendarSettings::workingHours();
        }
        TransactionLock::acquire('calendar_settings', $companyId);
        $settings = CalendarSettings::query()->first();
        if ($settings === null || $settings->version !== $this->expectedVersion) {
            throw new ConflictException('Nastavení kalendáře nemá očekávanou verzi.');
        }
        $override = CalendarMemberWorkingHours::query()->where('membership_id', $member->id)->first();
        if (($override === null && $week === null) || ($override !== null && $week !== null && $override->working_hours === $week)) {
            return ['calendar_settings_id' => $settings->id, 'version' => $settings->version];
        }
        AggregateVersion::advance($settings, $settings->version);
        if ($week === null) {
            $override->delete();
        } else {
            $override ??= new CalendarMemberWorkingHours;
            $override->fill(['membership_id' => $member->id, 'working_hours' => $week]);
            $override->save();
        }
        $context->record(CalendarSettingsChanged::class, $settings->id, ['version' => $settings->version]);

        return ['calendar_settings_id' => $settings->id, 'version' => $settings->version];
    }
}
