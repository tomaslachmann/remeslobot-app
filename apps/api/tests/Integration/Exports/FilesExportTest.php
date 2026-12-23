<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\Files\FilesPart;
use App\Domain\Exports\Parts\Files\JobFolder;
use App\Domain\Exports\Parts\QuotePdfs\QuotePdfsPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\ScanStatus;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Pdf\RenderQuotePdf;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\Rules;

uses(CleanDatabase::class);

/*
 * Nahrané soubory a PDF nabídek v exportu „Odnes si všechno“ (#1622, díl 3): tvar podle `docs/architektura/export-dat.md`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | fotka účtenky u zakázky | ve složce zakázky, `files.json` na ni vede |
 * | fotka zakázky, příloha zprávy bez zakázky, účtenka režie | složka zakázky, jinak `files/no-job/` |
 * | zavirovaný, neověřený a nezkontrolovaný soubor | ve výčtu chybějícího s důvodem, export doběhne |
 * | obsah v úložišti chybí | ve výčtu, ostatní soubory v archivu jsou |
 * | název zakázky s lomítky, tečkami a rozloženou diakritikou | bezpečná složka v NFC, dvě zakázky téhož názvu mají dvě |
 * | vymazaný člověk | soubory jeho zakázky, jeho zpráv i PDF nabídek chybí, účtenka zůstává |
 * | účtenka ze zprávy vymazaného | zůstává, náklad na ni vede |
 * | nedokončené nahrání | nikde |
 * | neznámý druh předmětu | část selže, soubor nezmizí potichu |
 * | cizí firma | nic, ani PDF nabídek |
 * | víc souborů než stránka | každý jednou |
 * | odeslaná nabídka | PDF každé odeslané verze; verze bez PDF je ve výčtu, koncept ne |
 */

beforeEach(function () {
    $this->travelTo('2027-03-01 23:30:00');
    config(['files.root' => sys_get_temp_dir().'/files-export-'.Str::uuid7()]);
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class, RenderQuotePdf::class]);
    $this->objects = new MemoryObjectStore;
    app()->instance(ObjectStore::class, $this->objects);
    $this->company = Companies::create('Hájek podlahy');
    $this->customer = People::create($this->company, 'Jana Horáková', '777000111');
});

afterEach(fn () => File::deleteDirectory(config('files.root')));

/** Nahraný soubor s výsledkem kontroly virů `$state`; `Pending` = kontrola ještě neproběhla. */
function uploadedFile(Company $company, string $suffix, string $subject = 'company', ?string $subjectId = null, ScanStatus $state = ScanStatus::Clean): string
{
    $system = Actor::system($company->id);
    $file = app(Files::class)->storeIncoming($system, FileFixtures::stream(FileFixtures::png($suffix)), $subject, $subjectId ?? $company->id, 'communication');
    if ($state !== ScanStatus::Pending) {
        app(Files::class)->recordScan($system, $file, $state);
    }

    return $file;
}

/** Náklad z fotky účtenky `$file`. */
function receiptCost(Company $company, string $file, ?string $job): void
{
    $result = CompanyActions::run($company, new RecordCost(CostOrigin::ReceiptPhoto, $file, $job, 'Hornbach', '2027-02-20', 123450, 'CZK', null, []), actor: Actor::tradesman($company->id, Proposals::tradesman($company)));
    expect($result->ok())->toBeTrue((string) $result->reason);
}

/**
 * Archiv, jak ho zapíše jediná část.
 *
 * @param  class-string<ExportPart>  $part
 * @return array<string, string> jméno => obsah
 */
function archiveOf(Company $company, string $part): array
{
    $export = (string) Str::uuid7();
    $store = app(ArchiveStore::class);
    $archive = $store->begin($company->id, $export);
    app($part)->write(Actor::system($company->id), $archive);
    $store->publish($company->id, $export, $archive, now()->addDay());
    $zip = new ZipArchive;
    expect($zip->open((string) $store->find($company->id, $export), ZipArchive::CHECKCONS))->toBeTrue();
    $entries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
    }

    return $entries;
}

/**
 * @param  array<string, string>  $entries
 * @return array<string, array<string, mixed>> záznamy `files.json` podle ID souboru
 */
function fileRecords(array $entries): array
{
    return array_column(json_decode($entries['files.json'], true, flags: JSON_THROW_ON_ERROR), null, 'file_id');
}

it('fotka účtenky je ve složce zakázky svého nákladu a files.json na ni vede', function () {
    $job = Jobs::create($this->company, $this->customer, 'Koupelna');
    $photo = uploadedFile($this->company, 'uctenka');
    receiptCost($this->company, $photo, $job);

    $entries = archiveOf($this->company, FilesPart::class);

    // 23:30 UTC je v pásmu firmy už druhý den.
    $path = 'files/Koupelna '.substr($job, -8)."/2027-03-02-{$photo}.png";
    expect(array_keys($entries))->toEqualCanonicalizing([$path, 'files.json'])
        ->and($entries[$path])->toBe(FileFixtures::png('uctenka'))
        ->and(json_decode($entries['files.json'], true))->toBe([[
            'file_id' => $photo,
            'path' => $path,
            'not_exported' => null,
            'type' => 'image/png',
            'size' => strlen(FileFixtures::png('uctenka')),
            'job' => "jobs/{$job}",
            'created_at' => '2027-03-02T00:30:00+01:00',
        ]]);
});

it('fotka zakázky je ve složce zakázky; příloha zprávy bez zakázky, účtenka režie a soubor firmy ve složce bez zakázky', function () {
    $job = Jobs::create($this->company, $this->customer, 'Koupelna');
    $message = (string) Rooms::sms($this->company, '+420777000111', 'Posílám fotku.')->messageId;
    $photo = uploadedFile($this->company, 'zakazka', 'job', $job);
    $loose = [uploadedFile($this->company, 'zprava', 'message', $message), uploadedFile($this->company, 'rezie'), uploadedFile($this->company, 'firma')];
    receiptCost($this->company, $loose[1], null);

    $entries = archiveOf($this->company, FilesPart::class);

    $folder = 'files/'.JobFolder::name($job, 'Koupelna');
    expect(array_keys($entries))->toEqualCanonicalizing([
        "{$folder}/2027-03-02-{$photo}.png", ...array_map(fn (string $file) => "files/no-job/2027-03-02-{$file}.png", $loose), 'files.json',
    ])->and(fileRecords($entries)[$loose[0]]['job'])->toBeNull();
});

it('zavirovaný, neověřený, nezkontrolovaný a v úložišti chybějící soubor: ve výčtu s důvodem, ostatní v archivu jsou', function () {
    $states = [
        uploadedFile($this->company, 'virus', state: ScanStatus::Infected) => ['infected', 'Soubor obsahoval virus, proto jsme ho smazali.'],
        uploadedFile($this->company, 'zamceny', state: ScanStatus::Unverifiable) => ['unverifiable', 'Soubor nešlo ověřit: kontrola virů ho nedokázala celý prohlédnout.'],
        uploadedFile($this->company, 'novy', state: ScanStatus::Pending) => ['pending', 'Soubor ještě neprošel kontrolou virů.'],
        $lost = uploadedFile($this->company, 'ztraceny') => ['unreadable', 'Soubor nejde přečíst.'],
    ];
    $key = CompanyContext::run($this->company->id, fn () => DB::table('files')->join('file_objects', 'file_objects.id', '=', 'files.object_id')->where('files.id', $lost)->value('storage_key'));
    $this->objects->delete($key);
    $good = uploadedFile($this->company, 'dobry');

    $entries = archiveOf($this->company, FilesPart::class);

    expect(array_keys($entries))->toEqualCanonicalizing(["files/no-job/2027-03-02-{$good}.png", 'files.json', 'missing.txt']);
    $records = fileRecords($entries);
    expect($records)->toHaveCount(5)->and($records[$good]['not_exported'])->toBeNull();
    foreach ($states as $file => [$reason, $text]) {
        expect($records[$file])->toMatchArray(['path' => null, 'not_exported' => $reason])
            ->and($entries['missing.txt'])->toContain("files/no-job/2027-03-02-{$file}.png: {$text}\n");
    }
});

it('složka zakázky: bez nebezpečných znaků, v NFC, zkrácená a s koncem ID', function (string $title, string $folder) {
    expect(JobFolder::name('01890000-0000-7000-8000-0000deadbeef', $title))->toBe($folder);
})->with([
    'lomítka a dvojtečka' => ['Střecha: A/B\\C', 'Střecha A B C deadbeef'],
    'cesta ven' => ['../../etc', 'etc deadbeef'],
    'jen tečky' => ['..', 'deadbeef'],
    'řídicí a neviditelné znaky' => ["Kou\npelna\u{202E}", 'Kou pelna deadbeef'],
    'rozložená diakritika' => [(string) Normalizer::normalize('Střecha', Normalizer::FORM_D), 'Střecha deadbeef'],
    'dlouhý název' => [str_repeat('ž', 200), str_repeat('ž', 60).' deadbeef'],
]);

it('dvě zakázky téhož názvu mají každá svou složku', function () {
    $jobs = [Jobs::create($this->company, $this->customer, 'Koupelna'), Jobs::create($this->company, $this->customer, 'Koupelna')];
    foreach ($jobs as $number => $job) {
        uploadedFile($this->company, "foto {$number}", 'job', $job);
    }

    $folders = array_map(dirname(...), array_filter(array_keys(archiveOf($this->company, FilesPart::class)), fn (string $name) => $name !== 'files.json'));

    expect($folders)->toHaveCount(2)->and(array_unique($folders))->toHaveCount(2);
});

it('vymazaný člověk: soubory jeho zakázky, jeho zpráv ani jeho samého v exportu nejsou, účtenka a cizí soubory zůstanou', function () {
    $kept = People::create($this->company, 'Petr Malý', '777000222');
    $job = Jobs::create($this->company, $this->customer, 'Koupelna Horáková');
    $keptMessage = Rooms::sms($this->company, '+420777000222', 'Malý posílá fotku.');
    // Vymazaná jako kontaktní osoba v místnosti někoho jiného: místnost zůstane, její zpráva ztratí obsah.
    $contact = Rooms::sms($this->company, '+420777000111', 'Tady Horáková za Malého.', roomPersonId: $kept);
    expect($contact->roomId)->toBe($keptMessage->roomId);
    $own = Rooms::sms($this->company, '+420777000111', 'Horáková sama za sebe.');
    uploadedFile($this->company, 'zakazka', 'job', $job);
    uploadedFile($this->company, 'clovek', 'person', $this->customer);
    uploadedFile($this->company, 'kontakt', 'message', (string) $contact->messageId);
    uploadedFile($this->company, 'vlastni', 'message', (string) $own->messageId);
    $staying = [uploadedFile($this->company, 'maly', 'message', (string) $keptMessage->messageId), $receipt = uploadedFile($this->company, 'uctenka')];
    receiptCost($this->company, $receipt, $job);
    $staying[] = $sentReceipt = uploadedFile($this->company, 'uctenka ze zpravy', 'message', (string) $own->messageId);
    receiptCost($this->company, $sentReceipt, null);
    expect(fileRecords(archiveOf($this->company, FilesPart::class)))->toHaveCount(7);

    expect(CompanyActions::run($this->company, new ErasePerson($this->customer), actor: Rules::tradesman($this->company))->ok())->toBeTrue();

    $entries = archiveOf($this->company, FilesPart::class);
    expect(array_keys(fileRecords($entries)))->toEqualCanonicalizing($staying)
        ->and($entries)->toHaveCount(4)->and(implode(' ', array_keys($entries)))->not->toContain('Horákov');
});

it('cizí firma: její soubory v exportu nejsou', function () {
    $foreign = Companies::create('Novák instalace');
    uploadedFile($foreign, 'cizi');
    expect(Quotes::run($foreign, SendQuote::direct(Quotes::create($foreign), 1))->ok())->toBeTrue();

    expect(fileRecords(archiveOf($foreign, FilesPart::class)))->toHaveCount(1)
        ->and(archiveOf($this->company, FilesPart::class))->toBe(['files.json' => "[]\n"])
        ->and(array_keys(archiveOf($foreign, QuotePdfsPart::class)))->toBe(['missing.txt'])
        ->and(array_keys(archiveOf($this->company, QuotePdfsPart::class)))->toBe(['empty.txt']);
});

it('nedokončené nahrání v exportu není; soubor neznámého druhu předmětu část zastaví', function () {
    $file = uploadedFile($this->company, 'foto');
    $row = (array) CompanyContext::run($this->company->id, fn () => DB::table('files')->where('id', $file)->first());
    $copy = fn (array $values) => CompanyActions::run($this->company, new InsertRow('files', [...$row, 'id' => (string) Str::uuid7(), 'subject_id' => (string) Str::uuid7(), ...$values]));
    $copy(['announced' => false]);
    expect(array_keys(fileRecords(archiveOf($this->company, FilesPart::class))))->toBe([$row['id']]);

    $copy(['subject_type' => 'unknown']);
    expect(fn () => archiveOf($this->company, FilesPart::class))->toThrow(LogicException::class);
});

it('víc souborů, než je stránka: každý v archivu právě jednou', function () {
    $first = uploadedFile($this->company, 'foto');
    $row = (array) CompanyContext::run($this->company->id, fn () => DB::table('files')->where('id', $first)->first());
    $ids = [$first];
    // Tentýž obsah u dalších předmětů; soubor jich může mít víc.
    foreach (range(1, RecordsFile::CHUNK) as $ignored) {
        $ids[] = $id = (string) Str::uuid7();
        CompanyActions::run($this->company, new InsertRow('files', [...$row, 'id' => $id, 'subject_id' => (string) Str::uuid7()]));
    }

    $entries = archiveOf($this->company, FilesPart::class);

    expect(array_column(json_decode($entries['files.json'], true), 'file_id'))->toEqualCanonicalizing($ids)->and($entries)->toHaveCount(count($ids) + 1);
});

it('nabídky: PDF každé odeslané verze, verze bez PDF ve výčtu, koncept nikde; po výmazu zákazníka nic a mezi nahranými soubory PDF není', function () {
    $quote = Quotes::create($this->company, '777000333');
    expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    app()->call([new RenderQuotePdf($this->company->id, Quotes::revision($this->company, $quote)->id), 'handle']);
    $unrendered = Quotes::create($this->company, '777000444');
    expect(Quotes::run($this->company, SendQuote::direct($unrendered, 1))->ok())->toBeTrue();
    // Neodeslaná úprava odeslané nabídky.
    expect(CompanyActions::run($this->company, new EditQuote($quote, 2, Quotes::content('Nový vinyl')), actor: Rules::tradesman($this->company))->ok())->toBeTrue();

    $entries = archiveOf($this->company, QuotePdfsPart::class);

    expect(array_keys($entries))->toBe(["quotes/{$quote}-1.pdf", 'missing.txt'])
        ->and($entries["quotes/{$quote}-1.pdf"])->toStartWith('%PDF')
        ->and($entries['missing.txt'])->toContain("quotes/{$unrendered}-1.pdf: PDF se ještě připravuje, nebo ho nejde přečíst.")->not->toContain('-2.pdf')
        ->and(archiveOf($this->company, FilesPart::class))->toBe(['files.json' => "[]\n"]);

    foreach ([$quote, $unrendered] as $erased) {
        $customer = Jobs::load($this->company, Quotes::load($this->company, $erased)->job_id)->customer_person_id;
        expect(CompanyActions::run($this->company, new ErasePerson($customer), actor: Rules::tradesman($this->company))->ok())->toBeTrue();
    }
    expect(array_keys(archiveOf($this->company, QuotePdfsPart::class)))->toBe(['empty.txt']);
});
