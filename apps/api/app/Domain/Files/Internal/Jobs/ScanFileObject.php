<?php

namespace App\Domain\Files\Internal\Jobs;

use App\Domain\Actions\Actor;
use App\Domain\Files\FileObjectStatus;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\ScanNotices;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Scanning\MaintenanceWindow;
use App\Domain\Files\Scanning\VirusScanner;
use App\Domain\Files\ScanStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * Antivirová kontrola jednoho obsahu ve frontě (#160). Posílá ho konzument `file.stored`
 * (i po obnově po pádu) a nové nahrání už ohlášeného obsahu. Verdikt zapíše
 * `Files::recordScan`; upozornění založí konzument `file.scanned`. Zavirovaný obsah job smaže
 * z disku (rozhodnutí zakladatele v #160), neověřitelný jen zůstane skrytý. V nočním okně
 * údržby počká na jeho konec. Výpadek kontroly (výjimka) zopakuje; po vyčerpání pokusů obsah zůstane
 * nedostupný a řemeslník dostane upozornění.
 */
final class ScanFileObject implements ShouldQueue
{
    use Queueable;

    // Rozhodnutí zakladatele (#160): 3 pokusy, tedy 3 výpadky kontroly. Odklad v okně údržby
    // (`release`) se do nich nepočítá, proto je `tries` vyšší; znovu kontrolu spustí nové nahrání.
    public int $maxExceptions = 3;

    public int $tries = 10;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $companyId, public string $objectId) {}

    /** @throws FileRejected */
    public function handle(VirusScanner $scanner, ObjectStore $store, Files $files): void
    {
        if (($wait = MaintenanceWindow::secondsLeft()) !== null) {
            $this->release($wait);

            return;
        }
        $object = $this->object();
        if ($object === null || $object->status !== FileObjectStatus::Ready->value || ! is_string($object->storage_key)) {
            return;
        }
        $status = ScanStatus::tryFrom(is_string($object->scan_status) ? $object->scan_status : '');
        if ($status?->deletesContent() === true) {
            $store->delete($object->storage_key);
        }
        if ($status !== ScanStatus::Pending) {
            return;
        }
        $fileIds = $this->fileIds();
        if ($fileIds === []) {
            return;
        }
        $stream = $store->get($object->storage_key);
        try {
            $verdict = $scanner->scan($stream);
        } finally {
            fclose($stream);
        }
        $files->recordScan(Actor::system($this->companyId), $fileIds[0], $verdict->status, $verdict->signature);
        if ($verdict->status->deletesContent()) {
            $store->delete($object->storage_key);
        }
    }

    /** Pokusy došly: obsah zůstane nedostupný a řemeslník se to dozví. */
    public function failed(?Throwable $exception): void
    {
        $object = $this->object();
        if ($object !== null && $object->scan_status === ScanStatus::Pending->value) {
            app(ScanNotices::class)->notify($this->companyId, $this->fileIds(), null, null);
        }
    }

    private function object(): ?stdClass
    {
        $object = CompanyContext::run($this->companyId, fn () => DB::table('file_objects')->where('id', $this->objectId)->first(['storage_key', 'status', 'scan_status']));

        return $object instanceof stdClass ? $object : null;
    }

    /** @return list<string> dokončené soubory s tímto obsahem */
    private function fileIds(): array
    {
        $ids = CompanyContext::run($this->companyId, fn () => DB::table('files')->where('object_id', $this->objectId)->where('announced', true)->orderBy('id')->pluck('id')->all());

        return array_values(array_filter($ids, 'is_string'));
    }
}
