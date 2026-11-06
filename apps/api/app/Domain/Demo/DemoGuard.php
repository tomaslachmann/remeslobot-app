<?php

namespace App\Domain\Demo;

use Illuminate\Support\Facades\Config;

/**
 * Pojistka místní ukázky (#570): jediné místo podmínky pro registraci i `demo:seed`. Prostředí se
 * ptá jako první, takže mimo `APP_ENV=local` se nastavení SMS vůbec nečte.
 */
final class DemoGuard
{
    /** Proč ukázka nesmí běžet, nebo `null`, když smí. */
    public static function refusal(): ?string
    {
        if (! app()->environment('local')) {
            return 'demo:seed je dostupné jen v APP_ENV=local.';
        }

        return Config::get('sms.driver') === 'fake' ? null : 'Pro ukázková data nastav SMS_DRIVER=fake.';
    }

    public static function allows(): bool
    {
        return self::refusal() === null;
    }
}
