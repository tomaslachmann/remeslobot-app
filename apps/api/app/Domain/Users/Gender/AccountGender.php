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
}
