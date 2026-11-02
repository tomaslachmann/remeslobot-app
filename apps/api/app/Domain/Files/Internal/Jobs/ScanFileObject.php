<?php

namespace App\Domain\Files\Internal\Jobs;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Files\Internal\Actions\RecordScanResult;
use App\Domain\Files\Internal\ScanNotices;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Scanning\VirusScanner;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Kontrola virů jednoho obsahu ve frontě (#160). Výpadek kontroly (výjimka) job zopakuje
 * s odstupem; po vyčerpání pokusů obsah označí `failed` (dál nedostupný) a řemeslník dostane
 * upozornění. Nalezený virus obsah natrvalo skryje a řemeslník dostane upozornění.
 */
final class ScanFileObject implements ShouldQueue
{
    use Queueable;

    // Moje rozhodnutí (implementace): 5 pokusů během zhruba 40 minut.
    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public string $companyId, public string $objectId) {}

    public function handle(VirusScanner $scanner, ObjectStore $store, Actions $actions, ScanNotices $notices): void
    {
        $object = CompanyContext::run($this->companyId, fn () => DB::table('file_objects')->where('id', $this->objectId)->first(['storage_key', 'status', 'scan_status']));
        if (! $object instanceof stdClass || $object->status !== 'ready' || in_array($object->scan_status, ['clean', 'infected'], true) || ! is_string($object->storage_key)) {
            return;
        }
        $verdict = $scanner->scan($store->get($object->storage_key));
        $result = $this->record($actions, $verdict->clean ? 'clean' : 'infected', $verdict->signature);
        if (! $verdict->clean && $result['updated'] === true) {
            $notices->notify($this->companyId, $this->fileIds($result), 'infected', 'Soubor obsahoval virus, proto zůstane skrytý.');
        }
    }

    /** Pokusy došly: obsah zůstane nedostupný a řemeslník se to dozví. */
    public function failed(?Throwable $exception): void
    {
        $result = $this->record(app(Actions::class), 'failed', null);
        if ($result['updated'] === true) {
            app(ScanNotices::class)->notify($this->companyId, $this->fileIds($result), 'failed', 'Soubor se nepodařilo zkontrolovat na viry, proto zatím zůstává skrytý.');
        }
    }

    /** @return array<string, mixed> */
    private function record(Actions $actions, string $status, ?string $signature): array
    {
        $result = $actions->run(Actor::system($this->companyId), new RecordScanResult($this->objectId, $status, $signature));

        return $result->ok() ? $result->data : throw new RuntimeException('Výsledek kontroly virů nejde zapsat.');
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<string>
     */
    private function fileIds(array $result): array
    {
        $ids = $result['file_ids'] ?? [];

        return is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
    }
}
