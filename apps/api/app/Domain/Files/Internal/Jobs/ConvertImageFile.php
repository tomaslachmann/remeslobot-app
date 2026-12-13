<?php

namespace App\Domain\Files\Internal\Jobs;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Files\Consumers\ConvertScannedImages;
use App\Domain\Files\Conversion\ImageConverter;
use App\Domain\Files\Conversion\ImageDecoder;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Actions\RecordConversion;
use App\Domain\Files\Internal\Deletion\FileDeletion;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Scanning\MaintenanceWindow;
use App\Domain\Files\StoredFiles;
use App\Support\Database\SessionLock;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Převod nahraného obrázku na JPEG pro PDF (#1961; posílá ho {@see ConvertScannedImages}). Po úspěchu vede tentýž
 * soubor (stejné ID, předmět, třída uchování) na obsah JPEG a původní obsah se smaže (rozhodnutí zakladatele 13. 12.),
 * takže každé čtení (stažení, PDF, portál, model) dostane JPEG bez vědomí o převodu. Pořadí bezpečné při pádu:
 * JPEG se nejdřív uloží (dočasný systémový soubor), pak {@see RecordConversion} v jedné transakci vymění obsah
 * a původní pošle do výmazu, až potom se smaže z úložiště; nedokončený výmaz dokončí obnova (`files:recover`).
 * Převádí se jen nahraný (ne systémový) a čistý soubor, jednou. Poškozený obsah zapíše selhání hned (originál
 * zůstane, jedna událost, bez opakování); výpadek prostředí se zkusí znovu a po vyčerpání pokusů zapíše selhání také.
 * V nočním okně údržby kontroly virů (nahrávání stojí) počká na jeho konec.
 * Paměť pro obrázek job zvedne jen po dobu převodu (fotka 48 Mpx zabere v gd ~200 MB) a pak vrátí.
 */
final class ConvertImageFile implements ShouldQueue
{
    use Queueable;

    // Jako kontrola virů: 3 výpadky; odklad v okně údržby (`release`) se do nich nepočítá.
    public int $maxExceptions = 3;

    public int $tries = 10;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** Nad dva procesy dekodéru ({@see ImageDecoder::PROCESS_TIMEOUT}) s rezervou na kopii a uložení. */
    public int $timeout = 3 * ImageDecoder::PROCESS_TIMEOUT;

    /** Paměť PHP po dobu převodu, je-li mez nižší; ostatní joby workeru běží s výchozí mezí. */
    private const string MEMORY_LIMIT = '512M';

    public function __construct(public string $companyId, public string $fileId) {}

    /** @throws FileRejected */
    public function handle(ObjectStore $store, Files $files, ImageConverter $converter, Actions $actions, FileDeletion $deletion): void
    {
        if (($wait = MaintenanceWindow::secondsLeft()) !== null) {
            $this->release($wait);

            return;
        }
        // Zámek souboru: souběžný druhý job (dvojí událost, přehrání konzumenta) počká a pak převod najde hotový.
        SessionLock::run('file_conversion', $this->companyId.':'.$this->fileId, function () use ($store, $files, $converter, $actions, $deletion): void {
            $file = $this->file();
            if ($file === null) {
                return;
            }
            $path = tempnam(sys_get_temp_dir(), 'convert-');
            $previous = self::raiseMemoryLimit();
            try {
                $this->copy($store, $file, $path);
                $jpeg = $converter->toJpeg($file['mime'], $path);
            } finally {
                if ($previous !== null) {
                    // Vrátit jde jen nad aktuální spotřebu; obrázek už je uvolněný, jinak mez zůstane vyšší do konce procesu.
                    @ini_set('memory_limit', $previous);
                }
                if (is_string($path)) {
                    @unlink($path);
                }
            }
            $system = Actor::system($this->companyId);
            if ($jpeg === null) {
                $this->record($actions, $deletion, new RecordConversion($this->fileId, null), $file['sha256']);

                return;
            }
            // Zámek výsledku: souběžné převody téhož snímku (HEIC a PNG dají týž JPEG) by sdílely jeden dočasný soubor.
            SessionLock::run('file_conversion_result', $this->companyId.':'.hash('sha256', $jpeg), function () use ($files, $actions, $deletion, $system, $file, $jpeg): void {
                $stream = fopen('php://temp', 'w+b') ?: throw new RuntimeException('Dočasný stream nelze vytvořit.');
                fwrite($stream, $jpeg);
                rewind($stream);
                try {
                    $converted = $files->storeTrusted($system, $stream, $file['subject_type'], $file['subject_id'], $file['retention_class']);
                } finally {
                    fclose($stream);
                }
                try {
                    $this->record($actions, $deletion, new RecordConversion($this->fileId, $converted), $file['sha256']);
                } catch (Throwable $e) {
                    // Dočasný soubor nesmí zůstat, ani když pokusy dojdou; opakování JPEG uloží znovu.
                    $this->record($actions, $deletion, new RecordConversion($this->fileId, $converted, discard: true), hash('sha256', $jpeg));
                    throw $e;
                }
            });
        });
    }

    /**
     * Zápis výsledku pod zámkem obsahu `$sha256`, jako výmaz souboru: souběžné nahrání téhož obsahu nenaváže
     * na obsah, který se maže. Obsah, který zápis uvolnil, hned smaže z úložiště.
     *
     * @throws FileRejected
     */
    private function record(Actions $actions, FileDeletion $deletion, RecordConversion $conversion, string $sha256): void
    {
        $system = Actor::system($this->companyId);
        SessionLock::run('file_io', $this->companyId.':'.$sha256, function () use ($actions, $deletion, $system, $conversion): void {
            $released = $actions->run($system, $conversion)->data['released'] ?? null;
            if (is_string($released)) {
                $deletion->delete($system, $released);
            }
        });
    }

    /** Pokusy došly (výpadek prostředí): originál zůstane, převod se zapíše jako selhání. */
    public function failed(?Throwable $exception): void
    {
        Log::warning('Převod obrázku na JPEG selhal.', ['file_id' => $this->fileId, 'error' => $exception?->getMessage()]);
        if ($this->file() !== null) {
            app(Actions::class)->run(Actor::system($this->companyId), new RecordConversion($this->fileId, null));
        }
    }

    /** Zvedne mez paměti na {@see self::MEMORY_LIMIT}, je-li nižší (nikdy ji nesníží); vrátí původní, nebo `null`. */
    private static function raiseMemoryLimit(): ?string
    {
        $current = (string) ini_get('memory_limit');
        if ($current === '-1' || ini_parse_quantity($current) >= ini_parse_quantity(self::MEMORY_LIMIT)) {
            return null;
        }
        ini_set('memory_limit', self::MEMORY_LIMIT);

        return $current;
    }

    /**
     * Nahraný čistý obrázek, který čeká na převod ({@see StoredFiles::needsConversion()}); jinak `null`.
     *
     * @return array{mime: string, storage_key: string, sha256: string, size: int, subject_type: string, subject_id: string, retention_class: string}|null
     */
    private function file(): ?array
    {
        $row = CompanyContext::run($this->companyId, fn () => StoredFiles::needsConversion($this->fileId) ? DB::table('files')
            ->join('file_objects', function (JoinClause $join) {
                $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
            })
            ->where('files.id', $this->fileId)
            ->first(['file_objects.mime', 'file_objects.storage_key', 'file_objects.sha256', 'file_objects.size', 'files.subject_type', 'files.subject_id', 'files.retention_class']) : null);
        if (! $row instanceof stdClass || ! is_string($row->mime) || ! is_string($row->storage_key) || ! is_string($row->sha256) || ! is_numeric($row->size)
            || ! is_string($row->subject_type) || ! is_string($row->subject_id) || ! is_string($row->retention_class)) {
            return null;
        }

        return [
            'mime' => $row->mime, 'storage_key' => $row->storage_key, 'sha256' => $row->sha256, 'size' => (int) $row->size,
            'subject_type' => $row->subject_type, 'subject_id' => $row->subject_id, 'retention_class' => $row->retention_class,
        ];
    }

    /** @param  array{storage_key: string, size: int}  $file */
    private function copy(ObjectStore $store, array $file, string|false $path): void
    {
        $target = is_string($path) ? fopen($path, 'wb') : false;
        if ($target === false) {
            throw new RuntimeException('Dočasný soubor převodu nejde založit.');
        }
        $source = $store->get($file['storage_key']);
        try {
            if (stream_copy_to_stream($source, $target) !== $file['size']) {
                throw new RuntimeException('Velikost uloženého souboru nesouhlasí.');
            }
        } finally {
            fclose($source);
            fclose($target);
        }
    }
}
