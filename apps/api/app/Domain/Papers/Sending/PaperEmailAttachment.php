<?php

namespace App\Domain\Papers\Sending;

use App\Domain\Actions\Actor;
use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Domain\Papers\Papers;
use App\Domain\Papers\PaperVersion;
use App\Domain\Papers\Pdf\RenderedPaperPdf;
use App\Domain\Papers\Rechecks\StillCurrent\PaperStillCurrentRecheck;
use App\Domain\Rooms\Outbound\TemplateAttachments\TemplateAttachment;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;

/**
 * PDF dokumentu v příloze e-mailu, kterým jde zákazníkovi (#2288; zakladatel 25. 12. 2026: „proc bychom pridavali step
 * navic pro zakaznika normalne, kdyz to muze mit v mailu“). Verze je ta, kterou zpráva nese ({@see AttachedPaper}); tentýž
 * soubor dá portál. Zprávu s verzí, kterou mezitím nahradila novější, nebo se zahozeným dokumentem zastaví už přeověření
 * ({@see PaperStillCurrentRecheck}). Zahozený dokument ani dokument psaný pro jiného člověka, než komu patří místnost
 * zprávy, se nepřiloží.
 */
final readonly class PaperEmailAttachment implements TemplateAttachment
{
    public function __construct(private RenderedPaperPdf $pdf) {}

    public function name(): string
    {
        return AttachedPaper::CLAIM;
    }

    public function of(RoomMessage $message): ?RenderedPdfFile
    {
        $attached = AttachedPaper::in(['claims' => $message->claims]);
        $version = $attached === null ? null : Papers::kept()->find($attached->paperId)?->versions()->find($attached->versionId);
        $customer = RoomCustomer::of($message->room_id);

        return ! $version instanceof PaperVersion || $customer === null || $version->customerId() !== $customer ? null
            : $this->pdf->ofVersion(Actor::system($message->company_id), $version, $version->title);
    }
}
