<?php

namespace App\Domain\Demo;

use Illuminate\Support\Facades\Config;

/**
 * Pojistka místní ukázky (#570): jediné místo podmínky pro registraci, `demo:seed` i vývojové
 * příkazy simulátoru zákazníka (#545). Prostředí se ptá jako první, takže mimo `APP_ENV=local`
 * se nastavení SMS vůbec nečte. Falešné SMS hlídá proto, aby odpovědi Báry neodešly ven.
 */
final class DemoGuard
{
    /**
     * Proč příkaz nesmí běžet, nebo `null`, když smí.
     *
     * @param  string  $command  příkaz, který se ptá; jen do textu odmítnutí
     */
    public static function refusal(string $command = 'demo:seed'): ?string
    {
        if (! app()->environment('local')) {
            return "{$command} je dostupné jen v APP_ENV=local.";
        }

        return Config::get('sms.driver') === 'fake' ? null : "Pro {$command} nastav SMS_DRIVER=fake.";
    }

    public static function allows(): bool
    {
        return self::refusal() === null;
    }
}
