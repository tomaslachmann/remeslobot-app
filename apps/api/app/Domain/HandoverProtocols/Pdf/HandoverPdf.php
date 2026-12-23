<?php

namespace App\Domain\HandoverProtocols\Pdf;

use App\Domain\Company\Company;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Documents\Printing\PrintedImage;
use App\Domain\Documents\Printing\PrintedParty;
use App\Domain\Documents\Printing\Typeset;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Files\Files;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Zdroj PDF podepsaného předávacího protokolu (#1952) pro stávající render dokladů (port `PdfRenderer`, #1448):
 * šablona `resources/typst/handover` se společnými částmi tištěných dokumentů, data (zhotovitel a zákazník jako
 * strany dokladu, zakázka, den podpisu, práce, výhrady) a fotky s podpisem jako přílohy, které šablona vloží jako
 * obrázky ({@see PrintedImage}). Čas vzniku PDF je čas podpisu, takže tentýž protokol dá vždy tytéž bajty.
 *
 * Fotku, kterou PDF vložit neumí, vynechá s viditelnou poznámkou; podepsaný protokol je neměnný, takže by jinak PDF
 * nevzniklo nikdy. Selže jen podpis, který vložit nejde (bez něj PDF nemá smysl), a soubor, který ještě čeká na
 * kontrolu virů nebo převod (job to zkusí znovu).
 */
final readonly class HandoverPdf
{
    private const string SIGNATURE = 'signature';

    public function __construct(private Files $files) {}

    /**
     * Zdroj PDF, nebo `null`, když protokol není podepsaný nebo už PDF má.
     *
     * @throws RenderFailed soubor ještě čeká na kontrolu virů nebo nejde přečíst, podpis nejde vložit
     */
    public function source(string $companyId, string $protocolId): ?PdfSource
    {
        $printed = CompanyContext::run($companyId, fn (): ?array => self::printed($protocolId));
        if ($printed === null) {
            return null;
        }
        [$data, $images, $signedAt] = $printed;

        return new PdfSource(resource_path('typst/handover'), $data, array_map(fn (PrintedImage $image): string => $image->bytes($this->files, $companyId), $images), $signedAt);
    }

    /**
     * Data tisku, obrázky podle jména přílohy (fotky v pořadí protokolu, podpis poslední) a čas podpisu; v kontextu firmy.
     *
     * @return array{array<string, mixed>, array<string, PrintedImage>, DateTimeImmutable}|null
     *
     * @throws RenderFailed
     */
    private static function printed(string $protocolId): ?array
    {
        $protocol = HandoverProtocol::query()->find($protocolId);
        if (! $protocol instanceof HandoverProtocol || $protocol->signed_at === null || $protocol->signature_file_id === null
            || DB::table('handover_protocol_renders')->where('protocol_id', $protocol->id)->exists()) {
            return null;
        }
        $company = Company::current();
        $job = Job::query()->findOrFail($protocol->job_id);
        $located = PrintedImage::locate([...$protocol->photoFileIds(), self::SIGNATURE => $protocol->signature_file_id]);
        $signature = $located[self::SIGNATURE];
        unset($located[self::SIGNATURE]);
        if (! $signature->embeddable()) {
            throw new RenderFailed('Podpis předávacího protokolu nejde vložit do PDF.');
        }
        $photos = [];
        $notes = [];
        foreach (array_values($located) as $index => $photo) {
            if ($photo->embeddable()) {
                $photos[$photo->attachment(sprintf('photo-%02d', $index + 1))] = $photo;
            } else {
                $notes[] = $photo->note($index + 1, ' Fotka zůstává uložená u zakázky.');
            }
        }
        $data = [
            'title' => 'Předávací protokol',
            'company' => PrintedParty::of(Parties::supplier($company, null)),
            'job' => $job->title,
            'customer' => PrintedParty::ofJobCustomer($job),
            'signed' => Typeset::number($protocol->signed_at->setTimezone($company->timezone->name)->format('j. n. Y')),
            'work' => $protocol->work,
            'reservations' => $protocol->reservations,
            'photos' => array_keys($photos),
            'photo_notes' => $notes,
            self::SIGNATURE => $signature->attachment(self::SIGNATURE),
        ];

        return [$data, [...$photos, $data[self::SIGNATURE] => $signature], $protocol->signed_at->toDateTimeImmutable()];
    }
}
