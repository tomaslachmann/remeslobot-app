<?php

namespace App\Support\Console;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArgvInput;

/**
 * Údržbové příkazy frameworku, které kontroly při startu aplikace vynechají (review #373 S1).
 * Kontrola je fail-closed: běží v HTTP, ve workeru i v každém příkazu. Aplikace ale musí jít vždycky
 * nainstalovat a opravit: `composer install` (`package:discover`), `docker compose run setup`
 * (`key:generate`, `migrate`), smazání zacachované konfigurace (`config:clear`, `optimize:clear`)
 * a výpis příkazů.
 *
 * Výjimky jsou výčet, ne pravidlo. Příkaz, který tu není, kontrolu projde, takže nový příkaz, který
 * pouští tahy (třeba `evals:run`), ji nesmí potichu přeskočit. Patří sem jen úklid frameworku,
 * který model ani režimy nepoužívá.
 */
final class MaintenanceCommands
{
    /** Vzory jmen příkazů ({@see Str::is()}). */
    private const array EXEMPT = [
        'list', 'help', 'completion',
        'package:discover', 'vendor:publish', 'key:generate', 'clear-compiled',
        'config:*', 'cache:*', 'optimize', 'optimize:*',
        'migrate', 'migrate:*',
        'down', 'up',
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
