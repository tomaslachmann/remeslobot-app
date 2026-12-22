<?php

namespace App\Domain\Users;

use Illuminate\Support\Facades\Config;
use LogicException;

/**
 * Nastavení přihlášení z `config/sign_in.php` s kontrolou: chybějící klíč nebo hodnota menší
 * než 1 je chyba nasazení, ne tiché 0 (které by třeba zablokovalo všechna přihlášení).
 */
final class SignInSettings
{
    public static function positive(string $key): int
    {
        $value = Config::integer("sign_in.{$key}");

        return $value > 0 ? $value : throw new LogicException("Nastavení sign_in.{$key} musí být kladné celé číslo.");
    }

    public static function text(string $key): string
    {
        $value = Config::string("sign_in.{$key}");

        return $value !== '' ? $value : throw new LogicException("Nastavení sign_in.{$key} nesmí být prázdné.");
    }

    /** Přepínač; chybějící nebo jiná než logická hodnota je chyba nasazení. */
    public static function flag(string $key): bool
    {
        return Config::boolean("sign_in.{$key}");
    }

    /** @return list<string> */
    public static function smsRegions(): array
    {
        /** @var list<string> */
        return Config::array('sign_in.sms_regions');
    }
}
