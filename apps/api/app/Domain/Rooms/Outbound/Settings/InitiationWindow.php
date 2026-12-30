<?php

namespace App\Domain\Rooms\Outbound\Settings;

use App\Domain\Company\Company;
use App\Domain\Rules\Kinds\InitiationWindow\InitiationWindowKind;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTargets;
use App\Support\Time\Timezone;
use App\Support\Time\WorkingHours;
use InvalidArgumentException;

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

    /**
     * Okno firmy z aktivního kontextu: z platné dohody, nebo bez ní výchozí. Uložená dohoda bez platného týdne je
     * poškozená a čtení selže ({@see RuleInEffect::invalidParams()}), výchozí okno tiše nevrátí.
     */
    public static function of(Company $company): WorkingHours
    {
        $rule = self::agreement();
        if ($rule === null) {
            return self::default($company->timezone);
        }
        $week = $rule->params['week'] ?? null;
        try {
            return WorkingHours::fromArray($company->timezone, is_array($week) ? $week : throw new InvalidArgumentException('týden chybí'));
        } catch (InvalidArgumentException $e) {
            throw $rule->invalidParams($e->getMessage());
        }
    }

    /** Platná dohoda firmy o době zpráv; `null`, když platí výchozí. */
    public static function agreement(): ?RuleInEffect
    {
        return app(RulesInEffect::class)->of(InitiationWindowKind::NAME, app(RuleTargets::class)->company());
    }

    public static function default(Timezone $timezone): WorkingHours
    {
        return WorkingHours::fromArray($timezone, array_fill_keys([1, 2, 3, 4, 5], self::DAYTIME));
    }
}
