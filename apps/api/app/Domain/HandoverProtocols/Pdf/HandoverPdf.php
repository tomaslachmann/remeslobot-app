<?php

namespace App\Domain\HandoverProtocols\Pdf;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Documents\Printing\Typeset;
use App\Domain\Files\Files;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use DateTimeImmutable;
use finfo;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Zdroj PDF podepsaného předávacího protokolu (#1952) pro stávající render dokladů (port `PdfRenderer`, #1448):
 * šablona `resources/typst/handover` se společnými částmi tištěných dokumentů, data (firma, zakázka, zákazník,
 * den podpisu, práce, výhrady) a fotky s podpisem jako přílohy, které šablona vloží jako obrázky. Čas vzniku PDF
 * je čas podpisu, takže tentýž protokol dá vždy tytéž bajty.
 */
final readonly class HandoverPdf
{
    /** Obrázky, které šablona umí vložit, podle typu obsahu (identifikátor MIME, ne jazyk). */
    private const array IMAGE_EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/svg+xml' => 'svg'];

    private const string SIGNATURE = 'signature';

    public function __construct(private Files $files) {}

    /**
     * Zdroj PDF, nebo `null`, když protokol není podepsaný nebo už PDF má.
     *
     * @throws RenderFailed fotka nebo podpis nejde přečíst (třeba ještě čeká na kontrolu virů) nebo ho šablona neumí vložit
     */
    public function source(string $companyId, string $protocolId): ?PdfSource
    {
        $printed = CompanyContext::run($companyId, fn (): ?array => self::printed($protocolId));
        if ($printed === null) {
            return null;
        }
        [$data, $files, $signedAt] = $printed;
        $attachments = [];
        $data['photos'] = [];
        foreach ($files as $name => [$fileId, $subjectType, $subjectId]) {
            $bytes = $this->bytes(Actor::system($companyId), $fileId, $subjectType, $subjectId);
            $file = $name.'.'.self::extension($bytes);
            $attachments[$file] = $bytes;
            if ($name === self::SIGNATURE) {
                $data[self::SIGNATURE] = $file;
            } else {
                $data['photos'][] = $file;
            }
        }

        return new PdfSource(resource_path('typst/handover'), $data, $attachments, $signedAt);
    }

    /**
     * Data tisku, soubory k vložení (fotky v pořadí protokolu, podpis poslední) a čas podpisu; v kontextu firmy.
     *
     * @return array{array<string, string|null>, array<string, array{string, string, string}>, DateTimeImmutable}|null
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
        $named = [];
        foreach ($protocol->photoFileIds() as $index => $id) {
            $named[sprintf('photo-%02d', $index + 1)] = $id;
        }
        $named[self::SIGNATURE] = $protocol->signature_file_id;
        $subjects = DB::table('files')->whereIn('id', array_values($named))->get(['id', 'subject_type', 'subject_id'])->keyBy('id');
        $files = [];
        foreach ($named as $name => $id) {
            $subject = $subjects->get($id);
            if (! is_string($subject?->subject_type) || ! is_string($subject->subject_id)) {
                throw new RenderFailed('Soubor předávacího protokolu chybí.');
            }
            $files[$name] = [$id, $subject->subject_type, $subject->subject_id];
        }
        $data = [
            'title' => 'Předávací protokol',
            'company' => $company->name,
            'job' => $job->title,
            'customer' => Person::query()->with('identifiers')->find($job->customer_person_id)?->shownName(),
            'signed' => Typeset::number($protocol->signed_at->setTimezone($company->timezone->name)->format('j. n. Y')),
            'work' => $protocol->work,
            'reservations' => $protocol->reservations,
        ];

        return [$data, $files, $protocol->signed_at->toDateTimeImmutable()];
    }

    /** @throws RenderFailed */
    private function bytes(Actor $system, string $fileId, string $subjectType, string $subjectId): string
    {
        try {
            $stream = $this->files->read($system, $fileId, $subjectType, $subjectId);
        } catch (ModelNotFoundException) {
            throw new RenderFailed('Fotka nebo podpis předávacího protokolu zatím nejde přečíst.');
        }
        try {
            $bytes = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        return is_string($bytes) ? $bytes : throw new RenderFailed('Fotka nebo podpis předávacího protokolu nejde přečíst.');
    }

    /** @throws RenderFailed */
    private static function extension(string $bytes): string
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return self::IMAGE_EXTENSIONS[$mime] ?? throw new RenderFailed('Fotku nebo podpis předávacího protokolu nejde vložit do PDF (nepodporovaný formát).');
    }
}
