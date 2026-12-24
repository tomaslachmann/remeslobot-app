<?php

namespace App\Domain\CustomerPortal\Papers;

use App\Domain\Actions\Actor;
use App\Domain\CustomerPortal\Page\PortalPaper;
use App\Domain\CustomerPortal\Pdf\PortalPdf;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Domain\Documents\Rendering\StoredPdf;
use App\Domain\Files\Files;
use App\Domain\Papers\Files\Subject\PaperSubject;
use App\Domain\Papers\Paper;
use App\Domain\Papers\Papers;
use App\Domain\Papers\PaperVersion;
use App\Domain\Papers\Pdf\PaperRenders;
use App\Domain\Papers\Sending\AttachedPaper;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Support\Tenancy\CompanyContext;

/**
 * Dokumenty v portálu (#2288): zákazník vidí jen verzi, kterou mu odnesla zpráva ({@see AttachedPaper}); rozepsaný
 * dokument, pozdější úpravu ani zprávu, která neodešla nebo ještě čeká, ne. Odkaz zakázky ukáže její dokumenty, odkaz na
 * člověka jeho dokumenty bez zakázky. Počítají se jen zprávy z místnosti dnešního zákazníka odkazu: po změně zákazníka
 * zakázky ten nový neuvidí, co dostal předchozí. Zahozený dokument z portálu zmizí.
 *
 * TODO(#2288): export odeslaných dokumentů (PDF a tabulka záznamů) jako další část exportu dat firmy.
 *
 * Identifikátorem PDF je ID verze jako u nabídky; cizí a neodeslané ID dá totéž co PDF, které ještě není.
 */
final readonly class PortalPapers implements PortalPdf
{
    public function __construct(private Files $files) {}

    /** @return list<PortalPaper> od posledního odeslaného; volá se v kontextu firmy odkazu */
    public static function page(PortalLink $link): array
    {
        return array_map(fn (PaperVersion $version): PortalPaper => new PortalPaper($version->id, $version->title, PaperRenders::pdfOf($version->id) !== null), self::sent($link));
    }

    public function pdf(PortalLink $link, string $id): ?RenderedPdfFile
    {
        return CompanyContext::run($link->company_id, function () use ($link, $id): ?RenderedPdfFile {
            $version = array_find(self::sent($link), fn (PaperVersion $version): bool => $version->id === strtolower($id));
            $fileId = $version === null ? null : PaperRenders::pdfOf($version->id);

            return $version === null || $fileId === null ? null
                : StoredPdf::open($this->files, Actor::system($link->company_id), $fileId, PaperSubject::NAME, $version->paper_id, "dokument-{$version->paper_id}.pdf");
        });
    }

    /** @return list<PaperVersion> naposledy odeslaná verze každého dokumentu odkazu */
    private static function sent(PortalLink $link): array
    {
        $room = RoomCustomer::roomIdOfPerson($link->customerId());
        $papers = $link->withJob(
            fn (string $jobId) => Papers::ofJob($jobId),
            fn () => Papers::kept()->where('person_id', $link->person_id)->get(),
        )->map(fn (Paper $paper): string => $paper->id)->all();
        if ($room === null || $papers === []) {
            return [];
        }
        $messages = RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($room))->where('direction', MessageDirection::Outbound)
            ->whereIn('status', array_map(fn (OutboundStatus $status): string => $status->value, OutboundStatus::left()))
            ->whereJsonContains('claims', [['kind' => AttachedPaper::CLAIM]])->orderByDesc('created_at')->orderByDesc('id')->get();
        $latest = [];
        foreach ($messages as $message) {
            foreach ($message->claims ?? [] as $claim) {
                if (($claim['kind'] ?? null) === AttachedPaper::CLAIM && in_array($claim['paper_id'] ?? null, $papers, true)) {
                    $latest[$claim['paper_id']] ??= is_string($claim['version_id'] ?? null) ? $claim['version_id'] : '';
                }
            }
        }
        $versions = PaperVersion::query()->whereKey(array_values(array_filter($latest)))->get()->keyBy('id');

        return array_values(array_filter(array_map(fn (string $id): ?PaperVersion => $versions->get($id), $latest)));
    }
}
