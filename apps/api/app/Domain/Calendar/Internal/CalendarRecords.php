<?php

namespace App\Domain\Calendar\Internal;

use App\Domain\Calendar\CalendarSettings;
use App\Domain\Calendar\InvalidCalendarSettings;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Company\MembershipState;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\Timezone;
use App\Support\Time\WorkingHours;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Sdílené načtení a ověření záznamů v aktivním firemním kontextu. */
final class CalendarRecords
{
    public static function company(): Company
    {
        return Company::query()->findOrFail(CompanyContext::active());
    }

    public static function activeMember(string $workerUserId): Membership
    {
        if (! Str::isUuid($workerUserId)) {
            throw (new ModelNotFoundException)->setModel(Membership::class);
        }

        return Membership::query()->where('user_id', $workerUserId)->where('state', MembershipState::Active->value)->firstOrFail();
    }

    /**
     * @param  array<mixed>  $input
     * @return array<int, list<array{string, string}>>
     */
    public static function week(Timezone $timezone, array $input): array
    {
        try {
            return WorkingHours::fromArray($timezone, $input)->toArray();
        } catch (InvalidArgumentException) {
            throw InvalidCalendarSettings::workingHours();
        }
    }

    public static function lockedSettings(string $companyId): ?CalendarSettings
    {
        TransactionLock::acquire('calendar_settings', $companyId);

        return CalendarSettings::query()->first();
    }
}
