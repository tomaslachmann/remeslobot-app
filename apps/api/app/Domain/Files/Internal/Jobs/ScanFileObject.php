<?php

namespace App\Domain\Files\Internal\Jobs;

use App\Domain\Actions\Actor;
use App\Domain\Files\FileObjectStatus;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\ScanNotices;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Scanning\VirusScanner;
use App\Domain\Files\ScanStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * Antivirová kontrola jednoho obsahu ve frontě (#160). Verdikt zapíše `Files::recordScan`
 * (#158); zavirovaný obsah zůstane natrvalo skrytý a řemeslník dostane oznámení. Výpadek
 * kontroly (výjimka) job zopakuje s odstupem; po vyčerpání pokusů obsah zůstane nedostupný
 * (`pending`) a řemeslník dostane oznámení. Nové nahrání téhož obsahu kontrolu spustí znovu.
 */
final class ScanFileObject implements ShouldQueue
{
    use Queueable;

    // Moje rozhodnutí (implementace): 5 pokusů během zhruba 40 minut.
    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public string $companyId, public string $objectId) {}

    public function handle(VirusScanner $scanner, ObjectStore $store, Files $files, ScanNotices $notices): void
    {
        $object = $this->object();
        $fileIds = $this->fileIds();
        if ($object === null || $object->status !== FileObjectStatus::Ready->value || $object->scan_status !== ScanStatus::Pending->value
            || ! is_string($object->storage_key) || $fileIds === []) {
            return;
        }
        $stream = $store->get($object->storage_key);
        try {
            $verdict = $scanner->scan($stream);
        } finally {
            fclose($stream);
        }
        $files->recordScan(Actor::system($this->companyId), $fileIds[0], $verdict->clean ? ScanStatus::Clean : ScanStatus::Infected);
        if (! $verdict->clean) {
            $notices->notify($this->companyId, $fileIds, 'infected', 'Soubor obsahoval virus, proto zůstane skrytý.');
        }
    }

    /** Pokusy došly: obsah zůstane nedostupný a řemeslník se to dozví. */
    public function failed(?Throwable $exception): void
    {
        $object = $this->object();
        if ($object !== null && $object->scan_status === ScanStatus::Pending->value) {
            app(ScanNotices::class)->notify($this->companyId, $this->fileIds(), 'failed', 'Soubor se nepodařilo zkontrolovat na viry, proto zatím zůstává skrytý.');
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
