<?php

namespace App\Domain\Company\Settings;

use App\Domain\Calendar\CalendarMemberWorkingHours;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Calendar\InvalidCalendarSettings;
use App\Domain\Calendar\WorkingWeek;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use LogicException;

/**
 * Čtení nastavení firmy a člena pro aplikaci (#1648). Jen čte: zápisy jdou přes Báru a její příkazy. Čte ve firemním
 * kontextu a jen členství uživatele `$userId`, takže cizí výchozí místo ani cizí pracovní doba se nevrátí.
 */
final readonly class MemberSettings
{
    /**
     * @throws InvalidCalendarSettings uložený týden není platný (poškozená data)
     * @throws LogicException uživatel nemá ve firmě aktivní členství; to ověřuje middleware `company`
     */
    public function of(Company $company, string $userId): MemberSettingsSnapshot
    {
        $member = Membership::activeFor($userId) ?? throw new LogicException('Členství ve firmě ověřuje middleware company.');
        $settings = CalendarSettings::query()->first();
        $own = CalendarMemberWorkingHours::query()->where('membership_id', $member->id)->first();

        return new MemberSettingsSnapshot(
            $company->trade,
            $company->region,
            $company->timezone->name,
            WorkingWeek::of($company->timezone, $settings === null ? [] : $settings->working_hours),
            $own?->working_hours === null ? null : WorkingWeek::of($company->timezone, $own->working_hours),
            $member->homeBase(),
        );
    }
}
