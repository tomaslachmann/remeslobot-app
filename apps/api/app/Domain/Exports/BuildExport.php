<?php

namespace App\Domain\Exports;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Exports\Actions\BeginExport;
use App\Domain\Exports\Actions\FinishExport;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\Parts\ExportPart;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Složí archiv exportu (#71): projde části jeho druhu ({@see ExportKinds}), zveřejní ZIP, zapíše konec platnosti
 * a řekne to řemeslníkovi ({@see AnnounceExport}). Běží ve vlastní frontě `exports` (#1622), ať za skládáním nečekají
 * zprávy zákazníkům a push z fronty `default`.
 * Pokus začíná vždy od prázdného archivu, takže opakování nic nezdvojí. Selhání části úlohu zopakuje; po posledním
 * pokusu vznikne archiv bez ní a výčet chybějícího ji uvede (story #72, UC-1). Když nejde složit ani tak, je export
 * neúspěšný a archiv se smaže. Hotový archiv všech dat nahradí dřívější ({@see FinishExport}).
 */
final class BuildExport implements ShouldQueue
{
    use Queueable;

    /** Fronta exportů s vlastním workerem (`config/queue.php`, služba `worker-exports`). */
    public const string QUEUE = 'exports';

    /** Kolikrát zkusí oznámení {@see self::failed()} a kolik milisekund mezi pokusy počká. */
    private const int ANNOUNCE_TIMES = 3;

    private const int ANNOUNCE_PAUSE_MS = 1000;

    public int $tries = 3;

    /**
     * Vypršený čas je rovnou neúspěch: další pokus nad týmiž daty by skončil stejně a frontu všech firem by držel znovu
     * celý limit. Opakuje se jen chyba, která přijde dřív.
     */
    public bool $failOnTimeout = true;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public string $companyId, public string $exportId)
    {
        // Timeout i `retry_after` určuje spojení workeru fronty; vlastní timeout jobu by timeout přebil i při opakování.
        $this->onQueue(self::QUEUE);
    }

    public function handle(ExportKinds $kinds, ArchiveStore $store, Actions $actions, AnnounceExport $announce): void
    {
        $system = Actor::system($this->companyId);
        $begun = $actions->run($system, new BeginExport($this->exportId));
        if (! $begun->ok()) {
            throw new RuntimeException("Začátek skládání exportu nejde zapsat: {$begun->reason}");
        }
        $export = $this->export();
        if ($begun->data['state'] !== CompanyExport::PREPARING) {
            // Dřívější pokus archiv dokončil a spadl až na oznámení, nebo oznámení čekalo na ráno.
            $this->announce($export, $announce);

            return;
        }
        $kind = $kinds->get($export->kind);
        $archive = $store->begin($this->companyId, $this->exportId, $kind->missingFile());
        foreach ($kind->parts($export) as $part) {
            $this->write($part, $system, $archive);
        }
        $expiresAt = $kind->validUntil(CarbonImmutable::now())->startOfSecond();
        $store->publish($this->companyId, $this->exportId, $archive, $expiresAt);
        $this->finish($actions, $store, new FinishExport($this->exportId, $expiresAt, $archive->missingCount(), $archive->items()));
        $this->announce($this->export(), $announce);
    }

    /**
     * Pokusy došly. Hotový export spadl až na oznámení: není neúspěšný, jen se o něm řemeslník ještě nedozvěděl.
     * Laravel `failed()` neopakuje, proto má oznámení pokusy tady; klíče z ID exportu ho nezdvojí.
     */
    public function failed(?Throwable $exception): void
    {
        $announce = app(AnnounceExport::class);
        $export = $this->export();
        $context = ['company_id' => $this->companyId, 'export_id' => $this->exportId, 'exception' => $exception === null ? null : $exception::class];
        if ($export->state === CompanyExport::READY) {
            Log::error('Export dat firmy je hotový, ale oznámení o něm se nepodařilo.', $context);
            retry(self::ANNOUNCE_TIMES, fn () => $announce->ready($export), self::ANNOUNCE_PAUSE_MS);

            return;
        }
        Log::error('Export dat firmy se nepodařilo složit.', $context);
        if ($export->state === CompanyExport::PREPARING) {
            $this->finish(app(Actions::class), app(ArchiveStore::class), new FinishExport($this->exportId, null));
            retry(self::ANNOUNCE_TIMES, fn () => $announce->failed($export), self::ANNOUNCE_PAUSE_MS);
        }
    }

    private function write(ExportPart $part, Actor $system, ExportArchive $archive): void
    {
        try {
            $part->write($system, $archive);
        } catch (Throwable $e) {
            if ($this->attempts() < $this->tries) {
                throw $e;
            }
            report($e);
            $archive->missing($part->title(), 'Tuhle část se nepodařilo připravit celou.');
        }
    }

    /** Zapíše výsledek; archiv exportu, který není hotový (neúspěch, mezitím ukončený) nebo ho hotový nahradil, na disku nezůstane. */
    private function finish(Actions $actions, ArchiveStore $store, FinishExport $finish): void
    {
        $result = $actions->run(Actor::system($this->companyId), $finish);
        if (! $result->ok()) {
            throw new RuntimeException("Výsledek exportu nejde zapsat: {$result->reason}");
        }
        if ($result->data['state'] !== CompanyExport::READY) {
            $store->discard($this->companyId, $this->exportId);
        }
        foreach (array_filter((array) ($result->data['replaced'] ?? []), is_string(...)) as $replaced) {
            $store->discard($this->companyId, $replaced);
        }
    }

    /** Hotový export oznámí; export, který mezitím nahradil nový ({@see StartExport}), neříká nic. */
    private function announce(CompanyExport $export, AnnounceExport $announce): void
    {
        if ($export->state === CompanyExport::READY) {
            $announce->ready($export);
        } elseif ($export->state === CompanyExport::FAILED && $export->self_started) {
            $announce->failed($export);
        }
    }

    private function export(): CompanyExport
    {
        return CompanyContext::run($this->companyId, fn () => CompanyExport::query()->findOrFail($this->exportId));
    }
}
