<?php

namespace App\Domain\Calendar\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Calendar\InvalidCalendarSettings;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Support\Database\TransactionLock;
use App\Support\Time\Timezone;
use App\Support\Time\WorkingHours;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

/** Sdílené načtení a ověření záznamů v aktivním firemním kontextu. */
final class CalendarRecords
{
    /** Nejdál dopředu, kam smí začínat obsazeno i nepřítomnost zapsané větou (moje volba, implementace). */
    public const int MAX_AHEAD_DAYS = 366;

    public static function company(): Company
    {
        return Company::current();
    }

    public static function activeMember(string $workerUserId): Membership
    {
        return Membership::activeFor($workerUserId) ?? throw (new ModelNotFoundException)->setModel(Membership::class);
    }

    /**
     * Zápis do vlastního kalendáře: aktér musí jednat za uživatele `$workerUserId` (člen, i přes parťáka), jinak
     * odmítnutí s kódem `$code`. Zákazníka odmítne dřív třída rizika (`CustomerNever`). Sdílí zápis obsazeno i nepřítomnosti.
     *
     * @throws Rejection
     */
    public static function assertOwnEntry(ActionContext $context, string $workerUserId, string $code, string $message): void
    {
        $actor = $context->actor;
        if (! $actor->actsForUser() || strtolower($actor->id ?? '') !== strtolower($workerUserId)) {
            throw new Rejection($code, $message);
        }
    }

    /**
     * @param  array<mixed>  $input
     * @return array<int, list<array{string, string}>>
     *
     * @throws InvalidCalendarSettings
     */
    public static function week(Timezone $timezone, array $input): array
    {
        try {
            return WorkingHours::fromArray($timezone, $input)->toArray();
        } catch (InvalidArgumentException $invalid) {
            throw InvalidCalendarSettings::workingHours($invalid->getMessage());
        }
    }

    public static function lockedSettings(string $companyId): ?CalendarSettings
    {
        TransactionLock::acquire('calendar_settings', $companyId);

        return CalendarSettings::query()->first();
    }
}
