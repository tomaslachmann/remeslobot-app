<?php

namespace App\Domain\Files\Consumers;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Files\Events\FileScanned;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\ScanNotices;
use App\Domain\Files\ScanStatus;
use App\Domain\Files\StoredFiles;
use Illuminate\Support\Facades\DB;

/**
 * Soubor, jehož obsah kontrolou neprošel (zavirovaný nebo neověřitelný), dostane upozornění
 * řemeslníkovi (#160). Událost `file.scanned` vzniká v transakci verdiktu i u každé nové vazby
 * na takový obsah, takže upozornění se neztratí ani po pádu a dostane ho každý soubor.
 * U zavirovaného obsahu zároveň pošle job, který ho smaže z disku. Smazaný soubor přeskočí.
 */
final readonly class NotifyScanResults implements Consumer
{
    public function __construct(private ScanNotices $notices) {}

    public function name(): string
    {
        return 'files.notify_scan_results';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Beginning;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(FileScanned::class)) {
            return;
        }
        /** @var array{object_id: string, result: string} $payload schéma typu události */
        $payload = $event->payload;
        $result = ScanStatus::from($payload['result']);
        if (! $result->hidesContent()) {
            return;
        }
        if ($result->deletesContent()) {
            dispatch(new ScanFileObject($event->companyId, $payload['object_id']))->afterCommit();
        }
        // Soubor smazaný mezi verdiktem a zpracováním události upozornění nedostane; výjimka
        // by jinak zastavila kurzor konzumenta všem firmám.
        if (! StoredFiles::exists($event->aggregateId)) {
            return;
        }
        $signature = DB::table('file_objects')->where('id', $payload['object_id'])->value('scan_signature');
        $this->notices->notify($event->companyId, [$event->aggregateId], $result, is_string($signature) ? $signature : null);
    }
}
