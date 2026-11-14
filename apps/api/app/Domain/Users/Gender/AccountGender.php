<?php

namespace App\Domain\Users\Gender;

/**
 * Rod účtu: v jakém rodě aplikace o členovi firmy mluví („řekla Jana“, „řekla jsi“). Kód ho ze
 * jména neodvozuje (ADR 0041); účet bez rodu nemá žádný a mluví se o něm jako dosud („řekl“).
 */
enum AccountGender: string
{
    case Female = 'female';
    case Male = 'male';

    /** Tvar textu pro tento rod: kód textu nerozumí, jen vybere jednu ze dvou hotových vět. */
    public function pick(string $female, string $male): string
    {
        return match ($this) {
            self::Female => $female,
            self::Male => $male,
        };
    }
}
