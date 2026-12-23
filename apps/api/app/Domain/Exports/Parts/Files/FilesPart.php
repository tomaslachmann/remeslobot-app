<?php

namespace App\Domain\Exports\Parts\Files;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Costs\Cost;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\Messages\MessagesPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\Files\Files;
use App\Domain\Files\ScanStatus;
use App\Domain\Files\StoredFiles;
use App\Domain\Files\Subjects\FileSubjectTypes;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;
use Symfony\Component\Mime\MimeTypes;

/**
 * Nahrané soubory firmy (#1622): fotky, účtenky a přílohy, jak je firma drží, `files/<zakázka>/<den>-<ID>.<přípona>`,
 * soubor bez zakázky ve složce {@see self::NO_JOB}. Účtenka patří do zakázky svého nákladu, ostatní do zakázky svého
 * předmětu. Jméno od odesílatele modul Files neuchovává.
 *
 * `files.json` vyjmenuje každý soubor: kde v archivu je, nebo proč v něm není. Přes něj vedou `file_id` nákladu
 * a `file_ids` zprávy na soubor. Zavirovaný, neověřený a chybějící soubor export nezastaví (ADR 0040), je i ve výčtu
 * chybějícího.
 *
 * PDF, která vytvořil systém, tu nejsou: doklady a nabídky mají vlastní části, předávací protokoly zatím ne (#1622).
 *
 * Soubory vymazaného člověka v exportu nejsou ({@see self::withoutErased()}). Účtenka nákladu zůstává, ať je u jeho
 * zakázky, nebo přišla v jeho zprávě: je to podklad pro účetní a výmaz ji u nákladu taky nechává.
 * TODO(#1569): až soubory smaže krok výmazu, filtr odsud zmizí.
 *
 * @phpstan-type UploadedFile array{file_id: string, subject_type: string, subject_id: string, type: string, size: int, state: ScanStatus, created_at: CarbonImmutable}
 * @phpstan-type PlacedFile array{file: UploadedFile, job: string|null, path: string, created_at: string|null}
 */
final readonly class FilesPart implements ExportPart
{
    public const string NO_JOB = 'no-job';

    /** Obsah souboru v úložišti chybí nebo je poškozený. */
    public const string UNREADABLE = 'unreadable';

    /** Proč soubor v archivu není, slovy pro řemeslníka; klíč je i v `files.json`. */
    public const array REASONS = [
        ScanStatus::Pending->value => 'Soubor ještě neprošel kontrolou virů.',
        ScanStatus::Infected->value => 'Soubor obsahoval virus, proto jsme ho smazali.',
        ScanStatus::Unverifiable->value => 'Soubor nešlo ověřit: kontrola virů ho nedokázala celý prohlédnout.',
        self::UNREADABLE => 'Soubor nejde přečíst.',
    ];

    /** Druh záznamu Šuplíku v adrese; jako data, ne přes třídu z cizí domény (#538). */
    private const string JOBS = 'jobs';

    /** Přípony typů, které Symfony nezná nebo jim dává neobvyklou. */
    private const array EXTENSIONS = ['application/vnd.isdoc+xml' => ['isdoc'], 'audio/aac' => ['aac']];

    public function __construct(private Files $files, private FileSubjectTypes $subjects) {}

    public function name(): string
    {
        return 'files';
    }

    public function title(): string
    {
        return 'Soubory';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $company = $system->companyId ?? throw new LogicException('Export patří firmě.');
        // Soubory se kopírují, jak se výčet čte, takže v paměti je z obojího nejvýš jedna stránka.
        $archive->addText('files.json', (new RecordsFile($system))->addPages(fn (): Generator => $this->pages($system, $company, $archive))->chunks());
    }

    /** @return Generator<int, list<array<string, mixed>>> stránky záznamů `files.json`; soubory stránky už v archivu jsou */
    private function pages(Actor $system, string $company, ExportArchive $archive): Generator
    {
        $after = null;
        do {
            [$placed, $after] = CompanyContext::run($company, function () use ($after): array {
                $page = StoredFiles::uploaded($after, RecordsFile::CHUNK);

                return [$this->place($page, Company::current()->timezone), $page[RecordsFile::CHUNK - 1]['file_id'] ?? null];
            });
            // Obsah se kopíruje mimo transakci stránky.
            yield array_map(fn (array $file): array => $this->add($system, $archive, $file), $placed);
        } while ($after !== null);
    }

    /**
     * Zkopíruje soubor do archivu, nebo zapíše, proč tam není.
     *
     * @param  PlacedFile  $placed
     * @return array<string, mixed> záznam do `files.json`
     */
    private function add(Actor $system, ExportArchive $archive, array $placed): array
    {
        $file = $placed['file'];
        $reason = $file['state'] === ScanStatus::Clean ? null : $file['state']->value;
        $stream = $reason === null ? ExportArchive::attempt(fn () => $this->files->read($system, $file['file_id'], $file['subject_type'], $file['subject_id'])) : null;
        if ($stream === null) {
            $reason ??= self::UNREADABLE;
            $archive->missing($placed['path'], self::REASONS[$reason]);
        } else {
            try {
                $archive->addStream($placed['path'], $stream);
            } finally {
                fclose($stream);
            }
        }

        return [
            'file_id' => $file['file_id'],
            'path' => $reason === null ? $placed['path'] : null,
            'not_exported' => $reason,
            'type' => $file['type'],
            'size' => $file['size'],
            'job' => RecordsFile::address(self::JOBS, $placed['job']),
            'created_at' => $placed['created_at'],
        ];
    }

    /**
     * Ke každému souboru, který do exportu patří, jeho zakázka a cesta v archivu.
     *
     * @param  list<UploadedFile>  $files
     * @return list<PlacedFile>
     */
    private function place(array $files, Timezone $timezone): array
    {
        if ($files === []) {
            return [];
        }
        $receipts = Cost::query()->whereIn('file_id', array_column($files, 'file_id'))->pluck('job_id', 'file_id');
        // Účtenka zůstává, i když přišla ve zprávě vymazaného: náklad na ni v `costs.json` dál vede.
        $kept = $this->withoutErased(array_values(array_filter($files, fn (array $file): bool => ! $receipts->has($file['file_id']))));
        $keptIds = array_flip(array_column($kept, 'file_id'));
        $files = array_values(array_filter($files, fn (array $file): bool => $receipts->has($file['file_id']) || isset($keptIds[$file['file_id']])));
        $jobs = [];
        foreach ($files as $file) {
            // Účtenka bez zakázky je režie: její předmět (firma) zakázku taky nemá.
            $job = $receipts->get($file['file_id']) ?? $this->subjects->get($file['subject_type'])->jobId($file['subject_id']);
            $jobs[$file['file_id']] = is_string($job) ? $job : null;
        }
        $titles = Job::query()->whereIn('id', array_values(array_unique(array_filter($jobs))))->get(['id', 'title'])->keyBy('id');
        $types = new MimeTypes(self::EXTENSIONS);

        return array_map(function (array $file) use ($jobs, $titles, $types, $timezone): array {
            $job = $titles->get((string) $jobs[$file['file_id']]);
            $path = sprintf('files/%s/%s-%s.%s', $job === null ? self::NO_JOB : JobFolder::name($job->id, $job->title),
                $timezone->localDate($file['created_at']), $file['file_id'], $types->getExtensions($file['type'])[0] ?? 'bin');

            return ['file' => $file, 'job' => $job?->id, 'path' => $path, 'created_at' => RecordsFile::instant($file['created_at'], $timezone)];
        }, $files);
    }

    /**
     * Soubory bez těch, které patří vymazanému člověku: jeho zakázce, jemu samému a zprávám, které kvůli výmazu vynechává
     * i {@see MessagesPart::withoutErased()} (psal jako kontaktní osoba do místnosti někoho jiného). Předmět, který už
     * ve firmě není, je zpráva smazaná výmazem; neznámý druh předmětu je chyba celé části, ne tiché vynechání.
     *
     * @param  list<UploadedFile>  $files
     * @return list<UploadedFile>
     */
    private function withoutErased(array $files): array
    {
        $customers = [];
        $gone = [];
        foreach ($files as $file) {
            try {
                $customers[$file['file_id']] = $this->subjects->get($file['subject_type'])->customerId($file['subject_id']);
            } catch (ModelNotFoundException) {
                $gone[$file['file_id']] = true;
            }
        }
        $erased = Person::query()->whereNotNull('erased_at')->whereIn('id', array_values(array_unique(array_filter($customers))))->pluck('id')->flip();
        $messages = RoomMessage::query()->whereIn('id', array_values(array_unique(array_column($files, 'subject_id'))))->get(['id', 'room_id', 'job_id', 'author_person_id', 'reply_to_id']);
        $dropped = $messages->diff(MessagesPart::withoutErased($messages))->pluck('id')->flip();

        return array_values(array_filter($files, fn (array $file): bool => ! isset($gone[$file['file_id']])
            && ! $erased->has((string) ($customers[$file['file_id']] ?? '')) && ! $dropped->has($file['subject_id'])));
    }
}
