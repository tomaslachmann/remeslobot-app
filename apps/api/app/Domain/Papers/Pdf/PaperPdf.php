<?php

namespace App\Domain\Papers\Pdf;

use App\Domain\Company\Company;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Documents\Printing\PrintedImage;
use App\Domain\Documents\Printing\PrintedParty;
use App\Domain\Documents\Printing\Typeset;
use App\Domain\Files\Files;
use App\Domain\Papers\Content\Blocks\PaperBlockTypes;
use App\Domain\Papers\Formats\PaperFormat;
use App\Domain\Papers\Paper;
use App\Domain\Papers\PaperOwner;
use App\Domain\Papers\Papers;
use App\Domain\Papers\PaperVersion;
use App\Support\Tenancy\CompanyContext;
use DateTimeImmutable;

/**
 * Zdroj tisku verze dokumentu (#2286) pro PDF stávajícím renderem dokladů (port `PdfRenderer`, #1448, šablona
 * `resources/typst/paper`) i pro další formáty ({@see PaperFormat}, #2287). Jak se tiskne který druh bloku, ví modul
 * šablony `blocks/<druh>.typ`; tady se podle druhu nic nevětví. Strany, název i bloky jsou ze snímku verze a čas vzniku
 * souboru je čas verze, takže se soubor po změně údajů firmy nebo zákazníka nemění.
 *
 * Kdo má podepsat (`signers`), dostane na konci místo na podpis. Samotný podpis a záznam o něm přidá TODO(#2289).
 */
final readonly class PaperPdf
{
    /** Popisek místa na podpis podle strany z {@see PaperVersion::$signers}. */
    private const array SIGNATURES = ['company' => 'Podpis zhotovitele', 'customer' => 'Podpis zákazníka'];

    public function __construct(private Files $files, private PaperBlockTypes $types) {}

    /**
     * Zdroj souboru verze `$number` ve formátu `$format`, nebo `null`, když se nemá vykreslit: dokument je zahozený
     * nebo smazaný, verzi už nahradila novější, nebo soubor v tom formátu má.
     *
     * @throws RenderFailed fotka ještě čeká na kontrolu virů nebo převod, nebo nejde přečíst
     */
    public function source(string $companyId, string $paperId, int $number, string $format): ?PdfSource
    {
        $printed = CompanyContext::run($companyId, function () use ($paperId, $number, $format): ?array {
            $paper = Papers::kept()->find($paperId);
            if (! $paper instanceof Paper) {
                return null;
            }
            $version = $paper->latestVersion();

            return $version->number !== $number || PaperRenders::fileOf($version->id, $format) !== null ? null : $this->printed($version);
        });
        if ($printed === null) {
            return null;
        }
        [$data, $photos, $writtenAt] = $printed;

        return new PdfSource(resource_path('typst/paper'), $data, array_map(fn (PrintedImage $photo): string => $photo->bytes($this->files, $companyId), $photos), $writtenAt);
    }

    /**
     * Data tisku, fotky podle jména přílohy a čas verze; v kontextu firmy.
     *
     * @return array{array<string, mixed>, array<string, PrintedImage>, DateTimeImmutable}
     *
     * @throws RenderFailed
     */
    private function printed(PaperVersion $version): array
    {
        $fileIds = [];
        foreach ($version->content as $block) {
            $fileIds = [...$fileIds, ...$this->types->get($block['type'])->fileIds($block['slots'])];
        }
        $fileIds = array_values(array_unique($fileIds));
        $images = [];
        $photos = [];
        foreach (PrintedImage::locate($fileIds) as $index => $photo) {
            $name = $photo->embeddable() ? $photo->attachment(sprintf('photo-%02d', $index + 1)) : null;
            $images[$fileIds[$index]] = ['file' => $name, 'note' => $name === null ? $photo->note($index + 1) : null];
            if ($name !== null) {
                $photos[$name] = $photo;
            }
        }
        /** @var array{company: array<string, mixed>, customer: array<string, mixed>} $snapshot viz {@see PaperOwner::parties()} */
        $snapshot = $version->parties;
        $parties = ['company' => PrintedParty::of($snapshot['company']), 'customer' => PrintedParty::of($snapshot['customer'])];
        $data = [
            'title' => $version->title,
            'date' => Typeset::number($version->created_at->setTimezone(Company::current()->timezone->name)->format('j. n. Y')),
            'company' => $parties['company'],
            'customer' => $parties['customer'],
            'blocks' => array_map(fn (array $block): array => ['type' => $block['type'], 'slots' => $block['slots']], $version->content),
            'images' => $images,
            'signatures' => array_map(fn (string $party): array => ['caption' => self::SIGNATURES[$party], 'name' => $parties[$party]['name']], $version->signers),
        ];

        return [$data, $photos, $version->created_at->toDateTimeImmutable()];
    }
}
