<?php

namespace App\Domain\Drawer;

use App\Domain\Drawer\Records\RecordKinds;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Modul šuplíku (#842): registr druhů záznamů. Druh je modul v podsložce `Records` a registruje
 * se tagem tady, jinde ho nikdo nejmenuje.
 */
final class DrawerServiceProvider extends ServiceProvider
{
    public const string RECORD_KINDS = 'drawer.record_kinds';

    public function register(): void
    {
        // TODO(#862): tagovat druhy `people`, `jobs` a `visits`.
        // Registr má vlastní konstruktor (kontrola hranice druhů), proto vlastní továrna.
        $this->app->singleton(RecordKinds::class, fn (Application $app) => new RecordKinds($app->tagged(self::RECORD_KINDS)));
    }
}
