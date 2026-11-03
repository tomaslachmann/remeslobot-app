<?php

namespace App\Domain\Files\Consumers;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Files\Events\FileStored;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\ScanStatus;
use Illuminate\Support\Facades\DB;

/**
 * Každý ohlášený soubor s nezkontrolovaným obsahem pošle ke kontrole virů (#160), i když ho
 * ohlásila obnova po pádu. Job jde do fronty v transakci konzumenta (fronta `database` je na
 * stejném spojení), takže pád mezi nimi kontrolu neztratí (vzor `RoomTurnTrigger`).
 */
final readonly class ScanStoredFiles implements Consumer
{
    public function name(): string
    {
        return 'files.scan_stored';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(FileStored::class)) {
            return;
        }
        $object = DB::table('files')->join('file_objects', 'file_objects.id', '=', 'files.object_id')
            ->where('files.id', $event->aggregateId)->first(['file_objects.id', 'file_objects.scan_status']);
        if ($object !== null && is_string($object->id) && $object->scan_status === ScanStatus::Pending->value) {
            dispatch(new ScanFileObject($event->companyId, $object->id));
        }
    }
}
