<?php

namespace App\Domain\Company\Settings;

use App\Domain\Calendar\InvalidCalendarSettings;
use App\Domain\Calendar\WorkingHoursNow;
use App\Domain\Calendar\WorkingWeek;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Company\Persona\TradesmanAddress;

/**
 * Čtení nastavení firmy a člena pro aplikaci (#1648). Jen čte: zápisy jdou přes Báru a její příkazy. Čte ve firemním
 * kontextu a jen členství uživatele `$userId`, takže cizí výchozí místo ani cizí pracovní doba se nevrátí. Pracovní
 * dobu čte {@see WorkingHoursNow}, aby „vlastní nahrazuje firemní“ platilo jen na jednom místě.
 */
final readonly class MemberSettings
{
    /**
     * Neaktivní člen: `WorkingHoursNow::read` hodí `ModelNotFoundException` (404).
     *
     * @throws InvalidCalendarSettings uložený týden není platný (poškozená data)
     */
    public function of(Company $company, string $userId): MemberSettingsSnapshot
    {
        $hours = WorkingHoursNow::read($userId);
        $membership = Membership::activeFor($userId);

        return new MemberSettingsSnapshot(
            $company->trade,
            $company->region,
            $company->timezone->name,
            $hours->company ?? WorkingWeek::of($company->timezone, []),
            $hours->own,
            $membership?->homeBase(),
            $membership->address_form ?? TradesmanAddress::Informal,
            $membership?->salutation,
        );
    }
}
