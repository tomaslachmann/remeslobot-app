<?php

namespace App\Domain\Documents\Printing;

use App\Domain\Actions\Actor;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Files\Files;
use App\Domain\Files\ScanStatus;
use App\Domain\Files\StoredFiles;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Obrázek firmy, který se má vložit do tištěného dokumentu: fotky a podpis předávacího protokolu (#1952), fotky
 * dokumentu (#2286).
 *
 * Nahraný obrázek po převodu na JPEG (#1961) vede přímo na JPEG (HEIC z iPhonu tak projde), render jen počká, než
 * převod doběhne; převod, který nedoběhl do {@see StoredFiles::CONVERSION_WAIT_MINUTES} minut od kontroly virů, už
 * nečeká a soubor vloží, jak je, nebo ho vynechá. Co s obrázkem, který vložit nejde ({@see self::embeddable()}: převod
 * selhal a typ PDF nezná, soubor jiného typu, obsah skrytý kontrolou virů, smazaný soubor), rozhodne dokument; fotku
 * vynechá s viditelnou poznámkou ({@see self::note()}).
 */
final readonly class PrintedImage
{
    /** Obrázky, které šablona umí vložit, podle typu obsahu z modulu Files (identifikátor MIME, ne jazyk). */
    private const array EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private function __construct(
        private string $fileId,
        private string $subjectType,
        private string $subjectId,
        private ?string $extension,
        private bool $readable,
    ) {}

    /**
     * Obrázky podle klíčů `$fileIds`; volá se v kontextu firmy.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $fileIds
     * @return array<TKey, self>
     *
     * @throws RenderFailed obrázek ještě čeká na kontrolu virů nebo převod (job to zkusí znovu)
     */
    public static function locate(array $fileIds): array
    {
        // Před čtením typů obsahu: převod, který doběhne mezi nimi, tak nevede na JPEG s typem originálu.
        foreach ($fileIds as $fileId) {
            if (StoredFiles::awaitsConversion($fileId)) {
                throw new RenderFailed('Obrázek do PDF se ještě převádí do formátu pro PDF.');
            }
        }
        $stored = DB::table('files')->join('file_objects', function (JoinClause $join) {
            $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
        })->whereIn('files.id', array_values($fileIds))
            ->get(['files.id', 'files.subject_type', 'files.subject_id', 'file_objects.mime', 'file_objects.scan_status'])->keyBy('id');

        return array_map(function (string $fileId) use ($stored): self {
            $row = $stored->get($fileId);
            if (! is_string($row?->subject_type) || ! is_string($row->subject_id) || ! is_string($row->scan_status)) {
                return new self($fileId, '', '', null, false);
            }
            $scan = ScanStatus::from($row->scan_status);
            if ($scan === ScanStatus::Pending) {
                throw new RenderFailed('Obrázek do PDF ještě čeká na kontrolu virů.');
            }
            $extension = is_string($row->mime) ? self::EXTENSIONS[$row->mime] ?? null : null;

            return new self($fileId, $row->subject_type, $row->subject_id, $scan->hidesContent() ? null : $extension, ! $scan->hidesContent());
        }, $fileIds);
    }

    public function embeddable(): bool
    {
        return $this->extension !== null;
    }

    /** Jméno přílohy renderu: `$name` s příponou podle typu obsahu. */
    public function attachment(string $name): string
    {
        return $name.'.'.$this->extension;
    }

    /**
     * Poznámka místo fotky `$number`, kterou PDF vložit neumí.
     *
     * @param  string  $stays  co je s fotkou dál, když ji PDF jen neumí zobrazit
     */
    public function note(int $number, string $stays = ''): string
    {
        return $this->readable
            ? "Fotku č. {$number} se nepodařilo vložit do PDF: je ve formátu, který PDF neumí zobrazit.{$stays}"
            : "Fotku č. {$number} se nepodařilo vložit do PDF.";
    }

    /**
     * Obsah obrázku; volá se mimo kontext firmy.
     *
     * @throws RenderFailed
     */
    public function bytes(Files $files, string $companyId): string
    {
        try {
            $stream = $files->read(Actor::system($companyId), $this->fileId, $this->subjectType, $this->subjectId);
        } catch (ModelNotFoundException) {
            throw new RenderFailed('Obrázek do PDF zatím nejde přečíst.');
        }
        try {
            $bytes = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        return is_string($bytes) ? $bytes : throw new RenderFailed('Obrázek do PDF nejde přečíst.');
    }
}
