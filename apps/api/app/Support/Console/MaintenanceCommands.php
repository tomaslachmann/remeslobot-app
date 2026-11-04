<?php

namespace App\Support\Console;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArgvInput;

/**
 * Údržbové příkazy frameworku, které kontroly při startu aplikace vynechají (review #373 S1).
 * Kontrola je fail-closed: běží v HTTP, ve workeru i v každém příkazu. Aplikace ale musí jít vždycky
 * nainstalovat a opravit:
 * - `composer install` a `composer update` (`package:discover`, `vendor:publish`);
 * - `docker compose run setup` (`key:generate`, `migrate`);
 * - úklid a sestavení cache frameworku (`config:*`, `route:*`, `view:*`, `event:*`, `cache:*`,
 *   `optimize`, `clear-compiled`), aby šla zacachovaná konfigurace smazat;
 * - výpis a nápověda příkazů (`list`, `help`, `completion`).
 *
 * Výjimky jsou výčet, ne pravidlo. Příkaz, který tu není, kontrolu projde, takže nový příkaz, který
 * pouští tahy (třeba `workers:run`), ji nesmí potichu přeskočit. Patří sem jen úklid frameworku,
 * který model ani režimy nepoužívá.
 *
 * `down`/`up` tu nejsou (review #373 L1): s modelem, který režimy neumí, vrací HTTP 500 dřív, než
 * se ke slovu dostane middleware údržby, takže údržbový režim nic neopraví ani neukáže 503. Deploy,
 * který začíná `down`, se s chybnou konfigurací zastaví hned na začátku. V obvyklém pořadí `down`
 * (stará konfigurace) → `migrate` → `up` ale chybná nová konfigurace modelu shodí až `up`, takže
 * aplikace zůstane v údržbě, dokud se konfigurace neopraví (fail-closed); deploy proto má
 * konfiguraci modelu ověřit už před `down` (review #375 L2, #119).
 *
 * Pozor na nasazení (review #373 L2, #119): `migrate` (i `migrate --seed` a `migrate:fresh --seed`,
 * seedery běží ve stejném procesu) s modelem, který režimy neumí, proběhne. Deploy na chybné
 * konfiguraci modelu nezastaví migrace, ale až healthcheck (`/up` vrátí 500) a start workeru.
 */
final class MaintenanceCommands
{
    /** Vzory jmen příkazů ({@see Str::is()}). */
    private const array EXEMPT = [
        'list', 'help', 'completion',
        'package:discover', 'vendor:publish', 'key:generate',
        'migrate', 'migrate:*',
        'config:*', 'route:*', 'view:*', 'event:*', 'cache:*', 'optimize', 'optimize:*', 'clear-compiled',
    ];

    /** Běží teď údržbový příkaz frameworku? V HTTP nikdy. */
    public static function running(Application $app): bool
    {
        if (! $app->runningInConsole()) {
            return false;
        }
        $command = (new ArgvInput)->getFirstArgument();

        return $command !== null && Str::is(self::EXEMPT, $command);
    }
}
