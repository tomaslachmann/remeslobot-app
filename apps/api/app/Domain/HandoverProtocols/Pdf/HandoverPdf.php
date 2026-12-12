<?php

namespace App\Domain\HandoverProtocols\Pdf;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Documents\Printing\PrintedParty;
use App\Domain\Documents\Printing\Typeset;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Files\Files;
use App\Domain\Files\ScanStatus;
use App\Domain\Files\StoredFiles;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Zdroj PDF podepsaného předávacího protokolu (#1952) pro stávající render dokladů (port `PdfRenderer`, #1448):
 * šablona `resources/typst/handover` se společnými částmi tištěných dokumentů, data (zhotovitel a zákazník jako
 * strany dokladu, zakázka, den podpisu, práce, výhrady) a fotky s podpisem jako přílohy, které šablona vloží jako
 * obrázky. Čas vzniku PDF je čas podpisu, takže tentýž protokol dá vždy tytéž bajty.
 *
 * Nahranou fotku vloží v podobě převedené na JPEG (#1961; HEIC z iPhonu tak projde) a počká, než převod doběhne;
 * převod, který nedoběhl do {@see StoredFiles::CONVERSION_WAIT_MINUTES} minut od kontroly virů, už nečeká a fotku
 * vloží bez převodu, nebo vynechá s poznámkou.
 * Fotku, kterou PDF vložit neumí (převod selhal a typ PDF nezná, soubor jiného typu, obsah skrytý kontrolou virů),
 * PDF vynechá s viditelnou poznámkou; podepsaný protokol je neměnný, takže by jinak PDF nevzniklo nikdy. Selže jen podpis,
 * který vložit nejde (bez něj PDF nemá smysl), a soubor, který ještě čeká na kontrolu virů nebo převod (job to zkusí
 * znovu). Podpis se vkládá v původní podobě.
 */
final readonly class HandoverPdf
{
    /** Obrázky, které šablona umí vložit, podle typu obsahu z modulu Files (identifikátor MIME, ne jazyk). */
    private const array IMAGE_EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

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
        [$data, $files, $signedAt] = $printed;
        $attachments = [];
        $photos = [];
        foreach ($files as $name => [$fileId, $subjectType, $subjectId, $extension]) {
            $file = $name.'.'.$extension;
            $attachments[$file] = $this->bytes(Actor::system($companyId), $fileId, $subjectType, $subjectId);
            if ($name === self::SIGNATURE) {
                $data[self::SIGNATURE] = $file;
            } else {
                $photos[] = $file;
            }
        }
        $data['photos'] = $photos;

        return new PdfSource(resource_path('typst/handover'), $data, $attachments, $signedAt);
    }

    /**
     * Data tisku, soubory k vložení (fotky v pořadí protokolu, podpis poslední) a čas podpisu; v kontextu firmy.
     *
     * @return array{array<string, mixed>, array<string, array{string, string, string, string}>, DateTimeImmutable}|null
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
        $named = [];
        foreach ($protocol->photoFileIds() as $index => $id) {
            $named[$index + 1] = $id;
        }
        $named[self::SIGNATURE] = $protocol->signature_file_id;
        $stored = DB::table('files')->join('file_objects', function (JoinClause $join) {
            $join->on('files.object_id', '=', 'file_objects.id')->on('files.company_id', '=', 'file_objects.company_id');
        })->whereIn('files.id', array_values($named))
            ->get(['files.id', 'files.subject_type', 'files.subject_id', 'file_objects.mime', 'file_objects.scan_status'])->keyBy('id');
        $files = [];
        $notes = [];
        foreach ($named as $name => $id) {
            $row = $stored->get($id);
            if (! is_string($row?->subject_type) || ! is_string($row->subject_id) || ! is_string($row->scan_status)) {
                throw new RenderFailed('Soubor předávacího protokolu chybí.');
            }
            $scan = ScanStatus::from($row->scan_status);
            if ($scan === ScanStatus::Pending) {
                throw new RenderFailed('Fotka nebo podpis předávacího protokolu ještě čeká na kontrolu virů.');
            }
            $photo = is_int($name) ? sprintf('photo-%02d', $name) : null;
            // Fotku PDF vloží v převedené podobě (JPEG, #1961); originál i podpis zůstanou, jak jsou.
            $converted = $photo !== null && ! $scan->hidesContent() ? StoredFiles::convertedOf($id) : null;
            if ($converted !== null) {
                $files[$photo] = [$converted, $row->subject_type, $row->subject_id, 'jpg'];

                continue;
            }
            if ($photo !== null && StoredFiles::awaitsConversion($id)) {
                throw new RenderFailed('Fotka předávacího protokolu se ještě převádí do formátu pro PDF.');
            }
            $extension = $scan->hidesContent() ? null : (is_string($row->mime) ? self::IMAGE_EXTENSIONS[$row->mime] ?? null : null);
            if ($extension === null && $name === self::SIGNATURE) {
                throw new RenderFailed('Podpis předávacího protokolu nejde vložit do PDF.');
            }
            if ($extension === null) {
                $notes[] = $scan->hidesContent()
                    ? "Fotku č. {$name} se nepodařilo vložit do PDF."
                    : "Fotku č. {$name} se nepodařilo vložit do PDF: je ve formátu, který PDF neumí zobrazit. Fotka zůstává uložená u zakázky.";

                continue;
            }
            $files[$photo ?? $name] = [$id, $row->subject_type, $row->subject_id, $extension];
        }
        $customer = Person::query()->with('identifiers')->find($job->customer_person_id);
        $data = [
            'title' => 'Předávací protokol',
            'company' => PrintedParty::of(Parties::supplier($company, null)),
            'job' => $job->title,
            'customer' => $customer instanceof Person ? self::customer($customer) : null,
            'signed' => Typeset::number($protocol->signed_at->setTimezone($company->timezone->name)->format('j. n. Y')),
            'work' => $protocol->work,
            'reservations' => $protocol->reservations,
            'photos' => [],
            'photo_notes' => $notes,
        ];

        return [$data, $files, $protocol->signed_at->toDateTimeImmutable()];
    }

    /**
     * Zákazník jako strana dokladu ({@see Parties::person()}); bez fakturačního názvu i jména ho ukáže kontakt.
     *
     * @return array<string, string|null>
     */
    private static function customer(Person $person): array
    {
        $party = PrintedParty::of(Parties::person($person));
        $party['name'] = $party['name'] !== '' ? $party['name'] : ($person->shownName() ?? '');

        return $party;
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
}
