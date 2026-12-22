<?php

namespace App\Domain\Exports;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Exports\Actions\FinishExport;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\ExportParts;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Složí archiv exportu ve frontě `default` (#71): projde části z registru, zveřejní ZIP a zapíše konec platnosti.
 * Pokus začíná vždy od prázdného archivu, takže opakování nic nezdvojí. Selhání části úlohu zopakuje; po posledním
 * pokusu vznikne archiv bez ní a výčet chybějícího ji uvede (story #72, UC-1). Když nejde složit ani tak, je export
 * neúspěšný a archiv se smaže.
 */
final class BuildExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * Nejdelší běh, který dovolí `retry_after` fronty.
     *
     * TODO(#1622): fronta `default` má jediný worker a jdou přes ni i zprávy zákazníkům a push. S doklady ji export drží
     * vteřiny, se soubory by to byly minuty: před nimi potřebuje export vlastní frontu a worker.
     */
    public int $timeout = 180;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public string $companyId, public string $exportId) {}

    public function handle(ExportParts $parts, ArchiveStore $store, Actions $actions): void
    {
        if (! $this->preparing()) {
            return;
        }
        $system = Actor::system($this->companyId);
        $archive = $store->begin($this->companyId, $this->exportId);
        foreach ($parts->all() as $part) {
            $this->write($part, $system, $archive);
        }
        $expiresAt = CarbonImmutable::now()->addHours(CompanyExport::VALID_HOURS)->startOfSecond();
        $store->publish($this->companyId, $this->exportId, $archive, $expiresAt);
        $this->finish($actions, $store, new FinishExport($this->exportId, $expiresAt, $archive->missingCount()));
    }

    /** Pokusy došly. */
    public function failed(?Throwable $exception): void
    {
        Log::error('Export dat firmy se nepodařilo složit.', ['company_id' => $this->companyId, 'export_id' => $this->exportId, 'exception' => $exception === null ? null : $exception::class]);
        if ($this->preparing()) {
            $this->finish(app(Actions::class), app(ArchiveStore::class), new FinishExport($this->exportId, null));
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

    /** Zapíše výsledek; archiv exportu, který není hotový (neúspěch, mezitím ukončený), na disku nezůstane. */
    private function finish(Actions $actions, ArchiveStore $store, FinishExport $finish): void
    {
        $result = $actions->run(Actor::system($this->companyId), $finish);
        if (! $result->ok()) {
            throw new RuntimeException("Výsledek exportu nejde zapsat: {$result->reason}");
        }
        if ($result->data['state'] !== CompanyExport::READY) {
            $store->discard($this->companyId, $this->exportId);
        }
    }

    private function preparing(): bool
    {
        return CompanyContext::run($this->companyId, fn () => CompanyExport::query()->whereKey($this->exportId)->where('state', CompanyExport::PREPARING)->exists());
    }
}
