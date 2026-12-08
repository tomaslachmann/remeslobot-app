<?php

namespace App\Domain\Calendar\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Calendar\CalendarMemberWorkingHours;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Calendar\Events\MemberWorkingHoursChanged;
use App\Domain\Calendar\Internal\CalendarRecords;
use App\Domain\Calendar\InvalidCalendarSettings;
use App\Support\Database\TransactionLock;

/** Vlastní doba nahrazuje firemní; null obnoví výchozí při zachování verze. */
final readonly class SetMemberWorkingHours implements ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion, WithoutArea
{
    /** @param array<mixed>|null $workingHours */
    public function __construct(public string $workerUserId, public ?array $workingHours, public ?int $expectedVersion) {}

    /**
     * @throws InvalidCalendarSettings
     * @throws Rejection `own_working_hours_only`
     */
    public function handle(ActionContext $context): array
    {
        $actor = $context->actor;
        // Zákazníka odmítne už třída rizika (`CustomerNever`); člen, i přes parťáka, mění jen sebe.
        if ($actor->kind !== ActorKind::System && (! $actor->actsForUser() || strtolower($actor->id ?? '') !== strtolower($this->workerUserId))) {
            throw new Rejection('own_working_hours_only', 'Vlastní pracovní dobu mění člen pouze sám sobě.');
        }
        $company = CalendarRecords::company();
        $member = CalendarRecords::activeMember($this->workerUserId);
        if (CalendarSettings::query()->first() === null) {
            throw InvalidCalendarSettings::notConfigured();
        }
        $week = $this->workingHours === null ? null : CalendarRecords::week($company->timezone, $this->workingHours);
        TransactionLock::acquire('calendar_member_working_hours', $context->companyId().':'.$member->id);
        $override = CalendarMemberWorkingHours::query()->where('membership_id', $member->id)->first();
        if ($override === null) {
            if ($this->expectedVersion !== null) {
                throw new ConflictException('Nastavení člena dosud neexistuje.');
            }
            if ($week === null) {
                return ['member_settings_id' => null, 'version' => null];
            }
            $override = new CalendarMemberWorkingHours;
            $override->fill(['membership_id' => $member->id, 'working_hours' => $week, 'version' => 1]);
            $override->save();
        } else {
            if ($override->version !== $this->expectedVersion) {
                throw new ConflictException('Nastavení člena má jinou verzi.');
            }
            if ($override->working_hours === $week) {
                return ['member_settings_id' => $override->id, 'version' => $override->version];
            }
            $override->working_hours = $week;
            AggregateVersion::advance($override, $override->version);
            $override->save();
        }
        $context->record(MemberWorkingHoursChanged::class, $override->id, ['membership_id' => $member->id, 'version' => $override->version]);

        return ['member_settings_id' => $override->id, 'version' => $override->version];
    }
}
