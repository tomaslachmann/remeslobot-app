<?php

namespace App\Domain\Exports;

use App\Domain\Exports\Parts\Documents\DocumentsPart;
use App\Domain\Exports\Parts\ExportParts;
use Illuminate\Support\ServiceProvider;

/** Modul exportu dat firmy (CONTEXT: Export, #71). Nová část je nový modul v `Parts/<Část>` a řádek tady. */
final class ExportsServiceProvider extends ServiceProvider
{
    public const string PARTS = 'exports.parts';

    public function register(): void
    {
        $this->app->tag([DocumentsPart::class], self::PARTS);
        ExportParts::bind($this->app, self::PARTS);
    }
}
