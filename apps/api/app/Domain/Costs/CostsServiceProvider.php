<?php

namespace App\Domain\Costs;

use App\Domain\Ai\StartupCheck;
use App\Domain\Costs\Events\CostCancelled;
use App\Domain\Costs\Events\CostClarified;
use App\Domain\Costs\Events\CostCorrected;
use App\Domain\Costs\Events\CostReceiptAmountCorrected;
use App\Domain\Costs\Events\CostReceiptAttached;
use App\Domain\Costs\Events\CostReceiptDetached;
use App\Domain\Costs\Events\CostReceiptLinesRecorded;
use App\Domain\Costs\Events\CostRecorded;
use App\Domain\Costs\Events\CostRestored;
use App\Domain\Costs\PersonErasure\CostsErasureStep;
use App\Domain\Costs\Receipts\ReceiptReader;
use App\Domain\Costs\Receipts\ReceiptRetention;
use App\Domain\Costs\StepUndo\AttachedReceipt\AttachedReceiptUndo;
use App\Domain\Costs\StepUndo\CancelledCost\CancelledCostUndo;
use App\Domain\Costs\StepUndo\RecordedCost\RecordedCostUndo;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Files\FilesServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Steps\StepsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul nákladů (CONTEXT: Náklad, Účtenka; #504): typ události nákladu, uchování fotky účtenky
 * ({@see ReceiptRetention}) a kontrola modelu čtení účtenek při startu ({@see StartupCheck}): s nastavením,
 * které model neumí, by každá fotka účtenky skončila jako nepřečtená. Kroky nákladu jdou vrátit z deníku (#1549): zápis
 * zrušením, zrušení obnovením, doložení účtenky odpojením.
 */
final class CostsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([CostRecorded::class, CostClarified::class, CostCorrected::class, CostReceiptAttached::class, CostReceiptAmountCorrected::class, CostReceiptDetached::class, CostReceiptLinesRecorded::class, CostCancelled::class, CostRestored::class], EventsServiceProvider::TYPES);
        $this->app->tag([ReceiptReader::class], StartupCheck::TAG);
        $this->app->tag([ReceiptRetention::class], FilesServiceProvider::RETENTION_CLASSES);
        $this->app->tag([RecordedCostUndo::class, CancelledCostUndo::class, AttachedReceiptUndo::class], StepsServiceProvider::UNDOS);
        $this->app->tag([CostsErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
    }
}
