<?php

namespace App\Domain\Exports;

use App\Domain\Exports\Kinds\AccountantPack\AccountantPack;
use App\Domain\Exports\Kinds\CompanyData\CompanyDataExport;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\Parts\Documents\DocumentsPart;
use App\Domain\Exports\Parts\ExportParts;
use Illuminate\Support\ServiceProvider;

/**
 * Modul exportu dat firmy (CONTEXT: Export, #71). Nová část je nový modul v `Parts/<Část>` a řádek tady,
 * nový druh exportu modul v `Kinds/<Druh>`.
 */
final class ExportsServiceProvider extends ServiceProvider
{
    public const string PARTS = 'exports.parts';

    public const string KINDS = 'exports.kinds';

    public function register(): void
    {
        $this->app->tag([DocumentsPart::class], self::PARTS);
        ExportParts::bind($this->app, self::PARTS);
        $this->app->tag([CompanyDataExport::class, AccountantPack::class], self::KINDS);
        ExportKinds::bind($this->app, self::KINDS);
    }
}
