<?php

use App\Domain\Actions\Actor;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\Parts\ExportParts;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Memories\HeldMemories;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\Actions\ChangeNotebookEntryState;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\Rules;

uses(CleanDatabase::class);

/*
 * Záznamy firmy v exportu jako JSON (#1621): tvar každého souboru podle `docs/architektura/export-dat.md`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | firma s 3 lidmi | `people.json` se 3 záznamy |
 * | zapomenutá paměť | kostra bez textu |
 * | cizí firma | nic |
 * | prázdná část | prázdné pole, ne chyba |
 * | vymazaný člověk | kostra, nic z vymazaného v žádném souboru |
 */

// `company.json` má vždy jeden záznam; ten, rozhovor, protokoly a dokumenty zkouší `FirmRecordsExportTest`.
const RECORD_FILES = ['agreements.json', 'appointments.json', 'calendar.json', 'conversation.json', 'costs.json', 'files.json', 'handover_protocols.json', 'jobs.json', 'memories.json', 'messages.json', 'notebook.json', 'papers.json', 'payments.json', 'people.json', 'price_list.json', 'quotes.json', 'rooms.json'];

beforeEach(function () {
    $this->travelTo('2027-03-01 09:00:00');
    config(['files.root' => sys_get_temp_dir().'/records-export-'.Str::uuid7()]);
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    $this->company = Companies::create('Hájek podlahy');
});

afterEach(fn () => File::deleteDirectory(config('files.root')));

/** @return array<string, string> soubor => obsah archivu ze všech skutečných částí */
function exportedFiles(Company $company): array
{
    $export = (string) Str::uuid7();
    $store = app(ArchiveStore::class);
    $archive = $store->begin($company->id, $export);
    foreach (app(ExportParts::class)->all() as $part) {
        $part->write(Actor::system($company->id), $archive);
    }
    expect($archive->missingCount())->toBe(0);
    $store->publish($company->id, $export, $archive, now()->addDay());

    return publishedFiles($company, $export);
}

/** @return array<string, string> soubor => obsah zveřejněného archivu */
function publishedFiles(Company $company, string $export): array
{
    $zip = new ZipArchive;
    expect($zip->open((string) app(ArchiveStore::class)->find($company->id, $export), ZipArchive::CHECKCONS))->toBeTrue();
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
    }
    ksort($files);

    return $files;
}

/** @return list<array<string, mixed>> */
function exportedRecords(Company $company, string $file): array
{
    return json_decode(exportedFiles($company)[$file], true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Účtenka z fotky s přečtenými položkami `$lines` (pořadí => název).
 *
 * @param  array<int, string>  $lines
 * @return array{string, string} ID nákladu a fotky
 */
function exportReceipt(Company $company, Actor $owner, string $supplier, array $lines): array
{
    $photo = app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png($supplier)), 'company', $company->id, 'communication');
    $cost = exportSetup($company, new RecordCost(CostOrigin::ReceiptPhoto, $photo, null, $supplier, '2027-02-20', 123450, 'CZK', 21425, []), $owner)['cost_id'];
    foreach ($lines as $position => $name) {
        exportReceiptLine($company, $cost, $photo, $position, $name);
    }

    return [$cost, $photo];
}

function exportReceiptLine(Company $company, string $cost, string $photo, int $position, string $name): void
{
    expect(CompanyActions::run($company, new InsertRow('cost_receipt_lines', [
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'cost_id' => $cost, 'file_id' => $photo, 'position' => $position, 'name' => $name,
        'quantity' => '1', 'unit' => 'piece', 'unit_price' => 100, 'total' => 100, 'unclear_fields' => '[]', 'created_at' => now(),
    ]))->ok())->toBeTrue();
}

/** Akce řemeslníka, která musí projít. */
function exportSetup(Company $company, object $action, ?Actor $actor = null): array
{
    $result = CompanyActions::run($company, $action, actor: $actor ?? Rules::tradesman($company));
    expect($result->ok())->toBeTrue($action::class.': '.$result->reason);

    return $result->data;
}

it('prázdná firma: každý soubor je prázdné pole', function () {
    expect(array_diff_key(exportedFiles($this->company), ['company.json' => true]))->toBe(array_fill_keys(RECORD_FILES, "[]\n"));
});

it('lidé: tři záznamy, identifikátory v E.164, neověřený kontakt a fakturační údaje; sloučený je jen předchozí adresa', function () {
    $jana = People::create($this->company, 'Jana Horáková', '777000111');
    exportSetup($this->company, new RecordUnverifiedContact($jana, null, ['phone' => '+420602111222']));
    exportSetup($this->company, SetPersonBillingDetails::withoutSignature($jana, 'Horáková interiéry', new BusinessAddress('Lipová', '12', 'Kolín', '28002', 'CZ'), '08812349', 'CZ08812349', People::load($this->company, $jana)['person']->version));
    $petr = People::create($this->company, 'Petr Malý', '777000222');
    exportSetup($this->company, new NamePerson($petr, null, ['short_name' => 'Malý', 'initial' => 'M', 'genitive' => 'Malého', 'dative' => 'Malému', 'accusative' => 'Malého', 'instrumental' => 'Malým'], 'pane Malý'));
    $unnamed = People::create($this->company, null, '777000333');
    $duplicate = People::create($this->company, 'Petr M.', '777000444');
    People::merge($this->company, $duplicate, $petr);

    $people = exportedRecords($this->company, 'people.json');

    expect($people)->toHaveCount(3)->and($people[0])->toBe([
        'address' => "people/{$jana}",
        'previous_addresses' => [],
        'kind' => 'individual',
        'name' => 'Jana Horáková',
        'short_name' => null,
        'initial' => null,
        'name_forms' => null,
        'gender' => null,
        'vocative' => null,
        'roles' => ['customer'],
        'identifiers' => [['type' => 'phone', 'value' => '+420777000111', 'verified' => $people[0]['identifiers'][0]['verified']]],
        'unverified_contacts' => [['type' => 'phone', 'value' => '+420602111222']],
        'billing' => ['name' => 'Horáková interiéry', 'address' => ['street' => 'Lipová', 'building_number' => '12', 'city' => 'Kolín', 'postal_code' => '28002', 'country' => 'CZ'], 'ico' => '08812349', 'dic' => 'CZ08812349'],
        'reply_mode' => 'normal',
        'preferred_channel' => null,
        'contact_refused' => false,
        'created_at' => '2027-03-01T10:00:00+01:00',
        'erased_at' => null,
    ])->and($people[1]['address'])->toBe("people/{$petr}")->and($people[1]['previous_addresses'])->toBe(["people/{$duplicate}"])->and($people[1]['vocative'])->toBe('pane Malý')
        ->and(array_column($people[1]['identifiers'], 'value'))->toEqualCanonicalizing(['+420777000222', '+420777000444'])
        ->and($people[2]['address'])->toBe("people/{$unnamed}")->and($people[2]['name'])->toBeNull()->and($people[2]['billing'])->toBeNull();
});

it('zakázky: zákazník, kontaktní osoba a obě strany zápisu poptávky', function () {
    $customer = People::create($this->company, 'Jana Horáková', '777000111');
    $contact = People::create($this->company, 'Petr Malý', '777000222');
    $job = Jobs::create($this->company, $customer, 'Koupelna', 'Lipová 12, Kolín');
    exportSetup($this->company, new AddJobContact($job, $contact, 'má klíče'));
    exportSetup($this->company, new KeepEnquiryBrief($job, 'Obklad 12 m²', 'Termín', BriefSide::Customer));
    exportSetup($this->company, new KeepEnquiryBrief($job, 'Křivé stěny', '', BriefSide::Company));

    expect(exportedRecords($this->company, 'jobs.json'))->toBe([[
        'address' => "jobs/{$job}",
        'title' => 'Koupelna',
        'status' => 'enquiry',
        'close_reason' => null,
        'close_note' => null,
        'customer' => "people/{$customer}",
        'contacts' => [['person' => "people/{$contact}", 'note' => 'má klíče']],
        'job_site_address' => 'Lipová 12, Kolín',
        'source_channel' => 'manual',
        'enquiry_brief' => ['about' => 'Obklad 12 m²', 'open' => 'Termín'],
        'company_brief' => ['about' => 'Křivé stěny', 'open' => ''],
        'created_at' => '2027-03-01T10:00:00+01:00',
    ]]);
});

it('termíny a kalendář: domluvený i jen nabídnutý termín, obsazeno a nepřítomnost s časem v pásmu firmy', function () {
    $scene = Appointments::scene($this->company);
    $agreed = $scene->agreed(Appointments::slot('2027-03-03 09:00'));
    $held = $scene->held($scene->assistant(), Appointments::slot('2027-03-04 09:00'));
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2027-03-05 08:00:00+01,2027-03-05 09:30:00+01)', 'created_at' => now(), 'updated_at' => now()]);
    $scene->calendarRow('absences', ['state' => 'ended', 'during' => '[2027-07-05,2027-07-12)', 'created_at' => now(), 'updated_at' => now()]);

    $appointments = array_column(exportedRecords($this->company, 'appointments.json'), null, 'address');
    $calendar = exportedRecords($this->company, 'calendar.json');

    expect($appointments)->toHaveCount(2)->and($appointments["visits/{$agreed}"])->toMatchArray([
        'kind' => 'survey',
        'state' => 'agreed',
        'end_reason' => null,
        'job' => "jobs/{$scene->jobId}",
        'parts' => [['starts_at' => '2027-03-03T09:00:00+01:00', 'ends_at' => '2027-03-03T10:00:00+01:00']],
        'replaces' => null,
        'created_at' => '2027-03-01T10:00:00+01:00',
    ])->and($appointments["visits/{$held}"]['state'])->toStartWith('awaiting_')
        ->and(array_keys($appointments["visits/{$held}"]))->toBe(['address', 'kind', 'state', 'end_reason', 'proposed_by', 'job', 'member', 'parts', 'replaces', 'created_at'])
        ->and($appointments["visits/{$held}"]['member'])->toBeString();
    $member = $appointments["visits/{$held}"]['member'];
    expect(array_map(fn (array $block) => array_diff_key($block, ['address' => true]), $calendar))->toBe([
        ['kind' => 'busy_time', 'member' => $member, 'source' => 'said', 'starts_at' => '2027-03-05T08:00:00+01:00', 'ends_at' => '2027-03-05T09:30:00+01:00'],
        ['kind' => 'absence', 'member' => $member, 'state' => 'ended', 'first_day' => '2027-07-05', 'return_date' => '2027-07-12'],
    ])->and($calendar[0]['address'])->toStartWith('busy_times/')->and($calendar[1]['address'])->toStartWith('absences/');
});

it('ceník: cena v haléřích, základ ceny jen u plátce, vyřazená položka zůstává', function () {
    PriceList::acceptSignatures();
    PriceList::retire($this->company, $retired = PriceList::confirmedItem($this->company, 'Stará položka', 100));
    $item = PriceList::item($this->company, 'Pokládka vinylu', 35050);

    $before = exportedRecords($this->company, 'price_list.json');
    PriceList::vatPayer($this->company, true);
    $payer = exportedRecords($this->company, 'price_list.json');

    expect(array_column($before, 'state', 'address'))->toBe(["price_list/{$retired}" => 'retired', "price_list/{$item}" => 'unconfirmed'])
        ->and($before[1])->toBe([
            'address' => "price_list/{$item}",
            'name' => 'Pokládka vinylu',
            'unit' => 'square_metre',
            'unit_price' => 35050,
            'currency' => 'CZK',
            'price_basis' => null,
            'vat_code' => null,
            'state' => 'unconfirmed',
            'origin' => PriceListItemOrigin::Dictation->value,
            'created_at' => '2027-03-01T10:00:00+01:00',
        ])->and($payer[1]['price_basis'])->toBe('net');
});

it('dohody: platná i ukončená verze s rozsahem', function () {
    $person = People::create($this->company, 'Jana Horáková', '777000111');
    $ended = Rules::id(Rules::agree($this->company, 'free', 'company', null, 'V pátek nepracujeme.'));
    $valid = Rules::id(Rules::agree($this->company, 'free', 'person', $person, 'Horákové volej až odpoledne.'));
    $this->travelTo('2027-03-02 09:00:00');
    exportSetup($this->company, new EndRule($ended));

    $agreements = exportedRecords($this->company, 'agreements.json');

    expect($agreements)->toHaveCount(2)
        ->and($agreements[0])->toMatchArray(['address' => "agreements/{$ended}", 'scope_type' => 'company', 'applies_to' => 'celá firma', 'valid_until' => '2027-03-02T10:00:00+01:00'])
        ->and($agreements[1])->toMatchArray([
            'address' => "agreements/{$valid}",
            'kind' => 'free',
            'sentence' => 'Horákové volej až odpoledne.',
            'scope_type' => 'person',
            'scope' => "people/{$person}",
            'origin' => 'sentence',
            'valid_from' => '2027-03-01T10:00:00+01:00',
            'valid_until' => null,
            'replaces' => null,
        ])->and(exportedFiles($this->company)['agreements.json'])->toContain('"params":{}');
});

it('paměť: zapomenutá i opravená je kostra bez textu, peníze v ní jsou', function () {
    $person = People::create($this->company, 'Jana Horáková', '777000111');
    $old = Memories::id(Memories::remember($this->company, 'Má kočku.', 'person', $person));
    $new = Memories::id(Memories::remember($this->company, 'Má psa.', 'person', $person, supersedes: $old));
    $forgotten = Memories::id(Memories::remember($this->company, 'Tajemství.'));
    Memories::forget($this->company, $forgotten);
    $money = Memories::id(Memories::remember($this->company, 'Platí pozdě.', aboutMoney: true));

    $memories = array_column(exportedRecords($this->company, 'memories.json'), null, 'address');

    expect($memories)->toHaveCount(4)->and($memories["memories/{$new}"])->toBe([
        'address' => "memories/{$new}",
        'kind' => 'fact',
        'text' => 'Má psa.',
        'subject' => 'person',
        'person' => "people/{$person}",
        'job' => null,
        'member' => null,
        'origin' => 'said',
        'about_money' => false,
        'remembered_at' => '2027-03-01T10:00:00+01:00',
        'valid_until' => null,
        'forgotten_at' => null,
        'replaces' => "memories/{$old}",
    ])->and($memories["memories/{$money}"]['text'])->toBe('Platí pozdě.');
    foreach ([$old, $forgotten] as $id) {
        expect($memories["memories/{$id}"])->toMatchArray(['text' => null, 'forgotten_at' => '2027-03-01T10:00:00+01:00']);
    }
    expect(exportedFiles($this->company)['memories.json'])->not->toContain('kočku')->not->toContain('Tajemství');
});

it('HeldMemories::forExport(): text toho, co Bára nedrží, nevydá už dotaz, ani když ho databáze ještě má', function () {
    $old = Memories::id(Memories::remember($this->company, 'Má kočku.'));
    $new = Memories::id(Memories::remember($this->company, 'Má psa.', supersedes: $old));
    $forgotten = Memories::id(Memories::remember($this->company, 'Tajemství.'));
    Memories::forget($this->company, $forgotten);
    expect(Memories::stored($this->company, $old)['text'])->toBe('Má kočku.');

    $memories = CompanyContext::run($this->company->id, fn () => HeldMemories::forExport()->get());

    expect($memories->pluck('text', 'id')->all())->toEqualCanonicalizing([$old => null, $new => 'Má psa.', $forgotten => null])
        ->and($memories->firstWhere('id', $new)?->text)->toBe('Má psa.')
        ->and(array_keys($memories->firstWhere('id', $old)?->getAttributes() ?? []))->not->toContain('origin_ref', 'invocation_id');
});

it('paměť o řemeslníkovi je v exportu, jen dokud je ve firmě sám; o tom, kdo už aktivním členem není, v něm není', function () {
    $user = Companies::user();
    Companies::addMember($this->company, $user);
    Memories::id(Memories::remember($this->company, 'Mezi 12 a 13 má klid.', 'tradesman', $user->id));

    $alone = exportedRecords($this->company, 'memories.json');
    expect($alone)->toHaveCount(1)->and($alone[0])->toMatchArray(['text' => 'Mezi 12 a 13 má klid.', 'subject' => 'tradesman', 'member' => $user->name]);

    $colleague = Companies::user();
    Companies::addMember($this->company, $colleague);
    Memories::id(Memories::remember($this->company, 'Ráno nemluví.', 'tradesman', $colleague->id));
    expect(exportedRecords($this->company, 'memories.json'))->toBe([]);

    // Odchod člena aplikace zatím neumí a řádek členství s pamětí smazat nejde: neaktivní člen je jen stav v databázi.
    expect(CompanyActions::run($this->company, new RunStatement("update memberships set state = 'pending' where user_id = ?", [$colleague->id]))->ok())->toBeTrue();
    expect(exportedRecords($this->company, 'memories.json'))->toBe($alone);
});

it('náklady: účtenka s položkami v haléřích a zrušený náklad s časem zrušení', function () {
    $user = Companies::user();
    Companies::addMember($this->company, $user);
    $owner = Actor::tradesman($this->company->id, $user->id);
    $job = Jobs::create($this->company, People::create($this->company, 'Jana Horáková', '777000111'));
    $photo = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png('uctenka')), 'company', $this->company->id, 'communication');
    $receipt = exportSetup($this->company, new RecordCost(CostOrigin::ReceiptPhoto, $photo, $job, 'Hornbach Brno', '2027-02-20', 123450, 'CZK', 21425, []), $owner)['cost_id'];
    CompanyActions::run($this->company, new InsertRow('cost_receipt_lines', [
        'id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'cost_id' => $receipt, 'file_id' => $photo, 'position' => 1, 'name' => 'Lepidlo',
        'quantity' => '2.5', 'unit' => 'package', 'unit_price' => 38990, 'total' => 97475, 'unclear_fields' => '[]', 'created_at' => now(),
    ]));
    CompanyActions::run($this->company, new InsertRow('cost_receipt_lines', [
        'id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'cost_id' => $receipt, 'file_id' => $photo, 'position' => 2, 'name' => 'Lišta',
        'quantity' => '1', 'unit' => 'piece', 'unit_price' => 25975, 'total' => null, 'unclear_fields' => '["total"]', 'created_at' => now(),
    ]));
    $cancelled = exportSetup($this->company, new RecordCost(CostOrigin::ReceiptPhoto, app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png('druha')), 'company', $this->company->id, 'communication'), null, 'Stavebniny', '2027-02-21', null, null, null, ['total', 'currency']), $owner)['cost_id'];
    exportSetup($this->company, new CancelCost($cancelled), $owner);

    $costs = exportedRecords($this->company, 'costs.json');

    expect($costs)->toHaveCount(2)->and($costs[0])->toBe([
        'address' => "costs/{$receipt}",
        'description' => null,
        'supplier' => 'Hornbach Brno',
        'purchased_on' => '2027-02-20',
        'total' => 123450,
        'vat_amount' => 21425,
        'currency' => 'CZK',
        'job' => "jobs/{$job}",
        'cost_only' => false,
        'origin' => 'receipt_photo',
        'file_id' => $photo,
        'unclear_fields' => [],
        'receipt_lines' => [
            ['position' => 1, 'name' => 'Lepidlo', 'quantity' => '2.5', 'unit' => 'package', 'unit_price' => 38990, 'total' => 97475, 'unclear_fields' => []],
            ['position' => 2, 'name' => 'Lišta', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => 25975, 'total' => null, 'unclear_fields' => ['total']],
        ],
        'created_at' => '2027-03-01T10:00:00+01:00',
        'cancelled_at' => null,
    ])->and($costs[1])->toMatchArray(['address' => "costs/{$cancelled}", 'total' => null, 'unclear_fields' => ['total', 'currency'], 'cancelled_at' => '2027-03-01T10:00:00+01:00']);
});

it('Zápisník zachová stav, množství, vazby na lidi a zakázku i místní čas opakované připomínky', function () {
    $company = $this->company;
    $writer = Actor::tradesman($company->id, Proposals::tradesman($company));
    $first = People::create($company, 'Jana Horáková', '777000111');
    $second = People::create($company, 'Petr Malý', '777000222');
    $job = Jobs::create($company, $first, 'Koupelna', 'Lipová 12, Kolín');
    $id = exportSetup($company, new AddNotebookEntry('Nákup', 'Silikon', 2, Unit::Piece, $job, 'conversation', personIds: [$second, $first]), $writer)['entry_id'];
    exportSetup($company, new ChangeNotebookEntryState($id, 'done'), $writer);
    exportSetup($company, new AddNotebookEntry('Úkoly', 'Objednat materiál', null, null, null, 'conversation', CarbonImmutable::parse('2027-03-02T08:30:00+01:00'), 'weekly', 2), $writer);

    [$purchase, $reminder] = exportedRecords($company, 'notebook.json');

    expect(['notebook', 'jobs', 'people'])->each->toBeIn(app(RecordKinds::class)->names());
    expect($purchase)->toMatchArray([
        'address' => "notebook/{$id}", 'list' => 'Nákup', 'text' => 'Silikon', 'quantity' => '2.000', 'unit' => 'piece',
        'state' => 'done', 'origin' => 'conversation', 'job' => "jobs/{$job}", 'remind_at' => null, 'recurrence' => null,
        'created_at' => '2027-03-01T10:00:00+01:00',
    ])->and($purchase['people'])->toEqualCanonicalizing(["people/{$first}", "people/{$second}"])
        ->and($reminder)->toMatchArray(['state' => 'open', 'job' => null, 'people' => [], 'quantity' => null, 'unit' => null, 'remind_at' => '2027-03-02T08:30:00+01:00'])
        ->and($reminder['recurrence'])->toMatchArray(['unit' => 'weekly', 'every' => 2, 'time' => '08:30']);
});

it('vymazaný člověk: v people.json je kostra a v žádném souboru nezbylo nic z vymazaného', function () {
    $erased = People::create($this->company, 'Jana Horáková', '777000111');
    exportSetup($this->company, new RecordUnverifiedContact($erased, null, ['phone' => '+420602111222']));
    $job = Jobs::create($this->company, $erased, 'Koupelna Horáková', 'Lipová 12, Kolín');
    exportSetup($this->company, new KeepEnquiryBrief($job, 'Horáková chce obklad', '', BriefSide::Customer));
    Memories::id(Memories::remember($this->company, 'Horáková má psa.', 'person', $erased));
    Memories::id(Memories::remember($this->company, 'Klíče má Horáková.', 'job', $job));
    Rules::id(Rules::agree($this->company, 'free', 'person', $erased, 'Horákové volej odpoledne.'));
    Rules::id(Rules::agree($this->company, 'free', 'job', $job, 'U Horákové se zouvej.'));
    $kept = People::create($this->company, 'Petr Malý', '777000222');
    exportSetup($this->company, new AddJobContact($job, $kept, 'Je to její švagr.'));
    exportSetup($this->company, new OverrideJobStatus($job, JobStatus::Lost, Jobs::load($this->company, $job)->version, CloseReason::Price, 'Našla levnějšího.'));
    $personal = ['Horákov', '777000111', '602111222', 'Lipová', 'psa', 'Klíče', 'švagr', 'levnějšího'];
    expect(implode('', exportedFiles($this->company)))->toContain(...$personal);

    $writer = Actor::tradesman($this->company->id, Proposals::tradesman($this->company));
    exportSetup($this->company, new AddNotebookEntry('Úkoly', 'Zavolat Janě Horákové', null, null, null, 'conversation', personIds: [$erased]), $writer);
    exportSetup($this->company, new ErasePerson($erased));

    $files = exportedFiles($this->company);
    $people = json_decode($files['people.json'], true);
    expect(array_column($people, 'address'))->toBe(["people/{$erased}", "people/{$kept}"])
        ->and($people[0])->toMatchArray(['name' => null, 'identifiers' => [], 'unverified_contacts' => [], 'billing' => null, 'erased_at' => '2027-03-01T10:00:00+01:00'])
        ->and(json_decode($files['jobs.json'], true)[0])->toMatchArray(['customer' => "people/{$erased}", 'title' => 'Zakázka', 'job_site_address' => null, 'enquiry_brief' => null])
        ->and($files['notebook.json'])->toBe("[]\n")
        ->and($files['memories.json'])->toBe("[]\n")->and($files['agreements.json'])->toBe("[]\n");
    foreach ($personal as $text) {
        expect(implode('', $files))->not->toContain($text);
    }
});

it('cizí firma: v exportu není nic z jejích záznamů', function () {
    $foreign = Companies::create('Novák instalace');
    $scene = Appointments::scene($foreign);
    $scene->agreed(Appointments::slot('2027-03-03 09:00'));
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2027-03-05 08:00:00+01,2027-03-05 09:30:00+01)', 'created_at' => now(), 'updated_at' => now()]);
    PriceList::item($foreign);
    Rules::id(Rules::agree($foreign, 'free', 'company', null, 'V pátek nepracujeme.'));
    Memories::id(Memories::remember($foreign, 'Má psa.', 'person', $scene->customerId));
    exportSetup($foreign, new AddNotebookEntry('Nákup', 'Silikon', null, null, null, 'conversation'), $scene->tradesman());
    exportSetup($foreign, new RecordCost(CostOrigin::ReceiptPhoto, app(Files::class)->storeTrusted(Actor::system($foreign->id), FileFixtures::stream(FileFixtures::png()), 'company', $foreign->id, 'communication'), null, 'Hornbach', '2027-02-20', 100, 'CZK', null, []), $scene->tradesman());

    Quotes::create($foreign, '777555444');
    Rooms::sms($foreign, '+420777555444');
    // Platba bez dokladu: vystavený doklad by do archivu přidal i soubory části dokladů.
    exportSetup($foreign, new InsertRow('payments', ['id' => (string) Str::uuid7(), 'company_id' => $foreign->id, 'source' => 'bank', 'amount' => 100, 'currency' => 'CZK', 'paid_on' => '2027-02-20', 'created_at' => now(), 'updated_at' => now()]));

    // Nahrané soubory cizí firmy zkouší `FilesExportTest` (fotka účtenky je tu soubor systému), zbytek `FirmRecordsExportTest`.
    foreach (array_diff_key(exportedFiles($foreign), array_flip(['files.json', 'conversation.json', 'handover_protocols.json', 'papers.json'])) as $file => $contents) {
        expect($contents)->not->toBe("[]\n", $file);
    }
    expect(array_diff_key(exportedFiles($this->company), ['company.json' => true]))->toBe(array_fill_keys(RECORD_FILES, "[]\n"));
});

it('víc záznamů než jedna dávka: každý právě jednou a od nejstaršího i přes hranici dávky', function () {
    $count = RecordsFile::CHUNK + 1;
    // Vloží se od nejnovějšího, takže správné pořadí nedá uložení v tabulce, jen řazení podle ID (UUID v7).
    $ids = array_map(fn (int $n) => (string) Str::uuid7(now()->addSeconds($n)), range(1, $count));
    CompanyActions::run($this->company, new RunStatement(
        "insert into price_list_items (id, company_id, name, unit, unit_price, currency, state, origin, created_at, updated_at) select id::uuid, ?, 'Položka ' || n, 'piece', n, 'CZK', 'unconfirmed', 'manual', now(), now() from unnest(string_to_array(?, ',')) with ordinality as items(id, n) order by n desc",
        [$this->company->id, implode(',', $ids)],
    ));

    expect(array_column(exportedRecords($this->company, 'price_list.json'), 'unit_price'))->toBe(range(1, $count));
});

it('sloučení, položky účtenek a popisky dohod se čtou po dávce, ne dotazem na záznam', function () {
    $user = Companies::user();
    Companies::addMember($this->company, $user);
    $owner = Actor::tradesman($this->company->id, $user->id);
    $person = People::create($this->company, 'Jana Horáková', '777000111');
    $other = People::create($this->company, 'Petr Malý', '777000222');
    Rules::id(Rules::agree($this->company, 'free', 'person', $other, 'Malému piš.'));
    Rules::id(Rules::agree($this->company, 'free', 'person', $person, 'Horákové volej až odpoledne.'));
    Rules::id(Rules::agree($this->company, 'free', 'person', $person, 'U Horákové se zouvej.'));
    [$first] = exportReceipt($this->company, $owner, 'Hornbach', [2 => 'Lišta', 1 => 'Lepidlo']);
    [, $photo] = exportReceipt($this->company, $owner, 'Stavebniny', [1 => 'Písek']);
    exportReceipt($this->company, $owner, 'Bauhaus', []);
    // Položka z fotky, kterou náklad už nemá.
    exportReceiptLine($this->company, $first, $photo, 1, 'Z jiné fotky');
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $files = exportedFiles($this->company);

    $reads = fn (string ...$parts): int => count(array_filter($queries, fn (string $sql) => array_filter($parts, fn (string $part) => ! str_contains($sql, $part)) === []));
    expect($reads('from "cost_receipt_lines"'))->toBe(1)
        // Řazení musí být v dotazu: bez něj položky seřadí jen index, který databáze zrovna zvolí, a výsledek by to neukázal.
        ->and($reads('from "cost_receipt_lines"', 'order by "cost_receipt_lines"."position" asc'))->toBe(1)
        ->and($reads('from "person_merges"', '"into_person_id" in ('))->toBe(1)
        ->and(count(array_filter($queries, fn (string $sql) => str_contains($sql, 'from "persons"') && str_ends_with($sql, 'limit 1'))))->toBe(2, 'jeden dotaz na každého ze dvou lidí, ne na každou ze tří dohod');
    expect(array_map(fn (array $cost) => array_column($cost['receipt_lines'], 'name'), json_decode($files['costs.json'], true)))->toBe([['Lepidlo', 'Lišta'], ['Písek'], []])
        ->and(array_map(fn (array $agreement) => strtok($agreement['applies_to'], ' '), json_decode($files['agreements.json'], true)))->toBe(['Petr', 'Jana', 'Jana']);
});

it('celá cesta: úloha exportu složí archiv se všemi soubory a daty firmy', function () {
    Queue::fake();
    $userId = Proposals::tradesman($this->company);
    $person = People::create($this->company, 'Jana Horáková', '777000111');
    $job = Jobs::create($this->company, $person, 'Koupelna', 'Lipová 12, Kolín');
    $old = Memories::id(Memories::remember($this->company, 'Má kočku.', 'person', $person));
    Memories::id(Memories::remember($this->company, 'Má psa.', 'person', $person, supersedes: $old));
    $export = exportSetup($this->company, new StartExport, Actor::tradesman($this->company->id, $userId))['export_id'];

    app()->call([new BuildExport($this->company->id, $export), 'handle']);

    $files = publishedFiles($this->company, $export);
    expect(array_keys($files))->toEqualCanonicalizing(['company.json', ...RECORD_FILES])
        ->and(array_column(json_decode($files['people.json'], true), 'name', 'address'))->toBe(["people/{$person}" => 'Jana Horáková'])
        ->and(array_column(json_decode($files['jobs.json'], true), 'customer', 'address'))->toBe(["jobs/{$job}" => "people/{$person}"])
        ->and(array_column(json_decode($files['memories.json'], true), 'text'))->toBe([null, 'Má psa.']);
});
