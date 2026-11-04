<?php

namespace App\Domain\Rooms\Outbound\Settings;

use App\Domain\Company\Company;
use App\Support\Time\Timezone;
use App\Support\Time\WorkingHours;

/**
 * Okno, ve kterém parťák smí zákazníkovi sám zahájit zprávu; mimo něj jsou tiché hodiny
 * (CONTEXT: Tiché hodiny). Je to nastavení firmy, ne konstanta: hodnotu mění jen řemeslník
 * (větou jako dohoda #260 a #261, v seznámení #75). Bez nastavení platí výchozí Po–Pá 8–18;
 * svátky vynechá {@see WorkingHours::on()} sám (rozhodnutí zakladatele 3. 11. 2026, bod 2).
 */
final class InitiationWindow
{
    /** Běžné denní hodiny výchozího okna. */
    public const array DAYTIME = [['08:00', '18:00']];

    /** Okno firmy z aktivního kontextu: uložené, nebo výchozí. */
    public static function of(Company $company): WorkingHours
    {
        $settings = OutboundSettings::query()->first();

        return $settings === null
            ? self::default($company->timezone)
            : WorkingHours::fromArray($company->timezone, $settings->initiation_window);
    }

    public static function default(Timezone $timezone): WorkingHours
    {
        return WorkingHours::fromArray($timezone, array_fill_keys([1, 2, 3, 4, 5], self::DAYTIME));
    }
}
