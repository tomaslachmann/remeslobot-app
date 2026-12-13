<?php

namespace App\Domain\Files\Consumers;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Files\Events\FileScanned;
use App\Domain\Files\Internal\Jobs\ConvertImageFile;
use App\Domain\Files\ScanStatus;

/**
 * Každý nahraný soubor, který prošel kontrolou virů, pošle k převodu na JPEG (#1961); co převést nejde (PDF, zvuk),
 * job přeskočí. Až po kontrole, aby dekodér nikdy nečetl nezkontrolovaný obsah. Job jde do fronty až po potvrzení
 * transakce konzumenta (vzor {@see NotifyScanResults}): převod ukládá soubor, a to jde jen mimo transakci. Znovu
 * přehraná událost pošle job, který hotový převod přeskočí.
 */
final readonly class ConvertScannedImages implements Consumer
{
    public function name(): string
    {
        return 'files.convert_scanned_images';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        if ($event->is(FileScanned::class) && ($event->payload['result'] ?? null) === ScanStatus::Clean->value) {
            dispatch(new ConvertImageFile($event->companyId, $event->aggregateId))->afterCommit();
        }
    }
}
