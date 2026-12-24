<?php

namespace App\Domain\Documents\Rendering;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Pdf\PdfRenderer;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Files\Scanning\MaintenanceWindow;
use App\Domain\People\Merge\UnmergedPerson;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Společný krok jobu renderu PDF (#1452, sjednoceno v #1952) pro každý {@see PdfRenderTarget}: render, uložení přes
 * modul Files mimo transakci a akce záznamu renderu. Opakování nic nezdvojí: cíl s hotovým renderem dá `null` zdroj,
 * stejné PDF (render je deterministický) Files vrátí jako tentýž soubor a akce s klíčem cíle druhý řádek nezapíše.
 * Jen když se mezi pokusy změní verze šablony a dva pokusy běží souběžně, zůstane soubor druhého pokusu bez řádku
 * renderu (platí první zápis); je to soubor předmětu s jeho třídou uchování, nic na něj neodkazuje.
 * Když člověka, kterého se PDF týká, během renderu vymazali (`person_erased`), PDF se zahodí a job tiše skončí.
 * Cíl s jiným formátem než PDF (Word dokumentu, #2287) předá vlastní render, všechno ostatní je společné.
 * V nočním okně údržby kontroly virů vrátí, za kolik sekund to zkusit znovu; job se tím vrátí do fronty.
 */
final readonly class StoreRenderedPdf
{
    public function __construct(private PdfRenderer $renderer, private Files $files, private Actions $actions) {}

    /**
     * @param  (Closure(PdfSource): array{string, string, string})|null  $render  render cíle ve tvaru {@see self::render()}, jinak PDF
     * @return int|null za kolik sekund to zkusit znovu (okno údržby), jinak `null`
     *
     * @throws RenderFailed|Rejection
     */
    public function run(PdfRenderTarget $target, ?Closure $render = null): ?int
    {
        if (($wait = MaintenanceWindow::secondsLeft()) !== null) {
            return $wait;
        }
        $source = $target->source();
        if ($source === null) {
            return null;
        }
        [$pdf, $templateVersion, $rendererVersion] = ($render ?? $this->render(...))($source);
        [$subjectType, $subjectId, $retention] = $target->storedAs();
        $system = Actor::system($target->renderCompanyId());
        $stream = fopen('php://temp', 'r+b') ?: throw new RenderFailed('PDF nejde připravit k uložení.');
        try {
            fwrite($stream, $pdf);
            rewind($stream);
            $fileId = $this->files->storeTrusted($system, $stream, $subjectType, $subjectId, $retention);
        } catch (FileRejected $rejected) {
            if ($rejected->reasonCode === UnmergedPerson::ERASED) {
                return null;
            }
            if ($rejected->reasonCode !== FileRejected::MAINTENANCE) {
                throw $rejected;
            }
            $wait = $rejected->data['retry_after'] ?? null;

            return is_int($wait) ? $wait : 60;
        } finally {
            fclose($stream);
        }
        $record = $target->recordRender($fileId, hash('sha256', $pdf), $templateVersion, $rendererVersion);
        $result = $this->actions->run($system, $record, $target->recordKey());
        if ($result->rejectionCode('') === UnmergedPerson::ERASED) {
            $this->discard($system, $fileId);

            return null;
        }
        if (! $result->ok()) {
            throw new Rejection($result->rejectionCode('render_record_failed'), $result->reason ?? 'Render PDF nejde zapsat.');
        }

        return null;
    }

    /**
     * PDF ze zdroje a čím vzniklo.
     *
     * @return array{string, string, string} obsah, otisk šablony, verze rendereru
     *
     * @throws RenderFailed
     */
    public function render(PdfSource $source): array
    {
        return [$this->renderer->render($source), $source->templateVersion(), $this->renderer->version()];
    }

    /**
     * Výmaz člověka proběhl během renderu (#1569): PDF s jeho údaji nesmí v úložišti zůstat. Smazat ho mohl už sám výmaz.
     *
     * @throws FileRejected
     */
    private function discard(Actor $system, string $fileId): void
    {
        try {
            $this->files->delete($system, $fileId);
        } catch (ModelNotFoundException) {
        }
    }

    /**
     * Pro akce záznamu renderu: do neměnného řádku jde jen soubor předmětu `$subjectType`/`$subjectId` s otiskem,
     * který sedí s uloženým obsahem. Volá se v kontextu firmy.
     *
     * @param  string  $reason  text odmítnutí pro daný cíl
     *
     * @throws Rejection
     */
    public static function assertStored(string $fileId, string $sha256, string $subjectType, string $subjectId, string $reason): void
    {
        $stored = DB::table('files')->join('file_objects', function (JoinClause $join) {
            $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
        })->where('files.id', $fileId)->where('files.subject_type', $subjectType)->where('files.subject_id', $subjectId)
            ->value('file_objects.sha256');
        if (! is_string($stored) || ! hash_equals($stored, $sha256)) {
            throw new Rejection('render_file_mismatch', $reason);
        }
    }
}
