<?php

namespace App\Domain\Rooms\Outbound\Settings;

use App\Domain\Company\Company;
use App\Domain\Rules\Kinds\InitiationWindow\InitiationWindowKind;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use App\Support\Time\Timezone;
use App\Support\Time\WorkingHours;

/**
 * Okno, ve kterém parťák smí zákazníkovi sám zahájit zprávu; mimo něj jsou tiché hodiny
 * (CONTEXT: Tiché hodiny). Je to dohoda firmy `initiation_window`, jediná pravda o okně (#260 část a2):
 * hodnotu mění jen řemeslník ({@see SetInitiationWindow}; větou #261, v seznámení #75). Bez dohody platí
 * výchozí Po–Pá 8–18; svátky vynechá {@see WorkingHours::on()} sám (rozhodnutí zakladatele 3. 11. 2026, bod 2).
 */
final class InitiationWindow
{
    /** Běžné denní hodiny výchozího okna. */
    public const array DAYTIME = [['08:00', '18:00']];

    /** Okno firmy z aktivního kontextu: z platné dohody, nebo výchozí. */
    public static function of(Company $company): WorkingHours
    {
        $week = app(RulesInEffect::class)->of(InitiationWindowKind::NAME, new RuleTarget)?->params['week'] ?? null;

        return is_array($week)
            ? WorkingHours::fromArray($company->timezone, $week)
            : self::default($company->timezone);
    }

    public static function default(Timezone $timezone): WorkingHours
    {
        return WorkingHours::fromArray($timezone, array_fill_keys([1, 2, 3, 4, 5], self::DAYTIME));
    }
}
