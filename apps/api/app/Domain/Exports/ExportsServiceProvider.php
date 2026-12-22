<?php

namespace App\Domain\Exports;

use App\Domain\Exports\Parts\Agreements\AgreementsPart;
use App\Domain\Exports\Parts\Appointments\AppointmentsPart;
use App\Domain\Exports\Parts\Calendar\CalendarPart;
use App\Domain\Exports\Parts\Costs\CostsPart;
use App\Domain\Exports\Parts\Documents\DocumentsPart;
use App\Domain\Exports\Parts\ExportParts;
use App\Domain\Exports\Parts\Jobs\JobsPart;
use App\Domain\Exports\Parts\Memories\MemoriesPart;
use App\Domain\Exports\Parts\People\PeoplePart;
use App\Domain\Exports\Parts\PriceList\PriceListPart;
use Illuminate\Support\ServiceProvider;

/** Modul exportu dat firmy (CONTEXT: Export, #71). Nová část je nový modul v `Parts/<Část>` a řádek tady. */
final class ExportsServiceProvider extends ServiceProvider
{
    public const string PARTS = 'exports.parts';

    public function register(): void
    {
        $this->app->tag([DocumentsPart::class], self::PARTS);
        // Záznamy firmy jako JSON (#1621).
        $this->app->tag([PeoplePart::class, JobsPart::class, AppointmentsPart::class, CalendarPart::class, PriceListPart::class, AgreementsPart::class, MemoriesPart::class, CostsPart::class], self::PARTS);
        ExportParts::bind($this->app, self::PARTS);
    }
}
