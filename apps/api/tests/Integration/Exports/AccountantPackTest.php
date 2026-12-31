<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\AccountantPack\AccountantPack;
use App\Domain\Exports\Kinds\AccountantPack\CsvFile;
use App\Domain\Exports\Messages\PackGaps;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\People\Actions\ErasePerson;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\GoldenTotals;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Balík pro účetní za měsíc (#301, tabulka chování ticketu): od akce přes úlohu exportu po obsah ZIPu. Render PDF je
 * fake a běží jobem z konzumenta `document.issued`; úlohu exportu pouští test sám.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    // Archivy i soubory má každý test ve své složce: části sady běží souběžně nad sdíleným úložištěm.
    config(['files.root' => sys_get_temp_dir().'/accountant-pack-'.Str::uuid7()]);
    FileFixtures::bindRetention();
    Queue::fake([RenderDocumentPdf::class, ScanFileObject::class, BuildExport::class]);
    $this->company = GoldenDocuments::company(false);
    $this->owner = Actor::tradesman($this->company->id, Proposals::tradesman($this->company));
    $this->travelTo('2026-10-20 10:00:00');

    $this->run = fn (object $action): Result => app(Actions::class)->run($this->owner, $action);
    /** Vystavená faktura s datem plnění `$taxable`; bez okamžiku se vystaví „teď“. */
    $this->invoice = function (string $taxable, array $input = CreditNotes::INVOICE): string {
        $id = DocumentDrafts::create($this->company);
        GoldenDocuments::issue($this->company, $id, [...$input, 'taxable_date' => $taxable], now()->toIso8601String());

        return $id;
    };
    $this->photo = fn (string $suffix): string => app(Files::class)->storeTrusted(
        Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png($suffix)), 'company', $this->company->id, 'communication',
    );
    $this->receipt = fn (?string $date, ?string $photo, int $total = 123450, string $supplier = 'Hornbach Brno', ?string $job = null): string => (string) ($this->run)(new RecordCost(
        CostOrigin::ReceiptPhoto, $photo, $job, $supplier, $date, $total, 'CZK', null, $date === null ? ['purchased_on'] : [],
    ))->data['cost_id'];
    $this->spoken = fn (string $date, string $description): string => (string) ($this->run)(new RecordCost(
        CostOrigin::Spoken, null, null, null, $date, 20005, 'CZK', null, [], $description,
    ))->data['cost_id'];
    $this->start = fn (string $day): Result => ($this->run)(new StartExport(AccountantPack::NAME, LocalDate::fromString($day)));
    /** Hotový balík za měsíc dne `$day`; `$render`: PDF dokladů se napřed vyrenderují. @return array<string, string> jméno => obsah */
    $this->pack = function (string $day, bool $render = true): array {
        $render && ($this->render)();
        $started = ($this->start)($day);
        expect($started->ok())->toBeTrue((string) $started->reason);
        $this->export = (string) $started->data['export_id'];
        app()->call([new BuildExport($this->company->id, $this->export), 'handle']);
        $zip = new ZipArchive;
        expect($zip->open((string) app(ArchiveStore::class)->find($this->company->id, $this->export), ZipArchive::CHECKCONS))->toBeTrue();
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        ksort($entries);

        return $entries;
    };
    $this->accountant = AccountantPacks::accountant($this->company);
    /** Hotový balík jako `pack`, který účetní hned odešel. */
    $this->sent = function (string $day, bool $render = true): array {
        $entries = ($this->pack)($day, $render);
        AccountantPacks::send($this->company, $this->accountant, $this->export);

        return $entries;
    };
    $this->render = function (): void {
        test()->artisan('events:work', ['--once' => true])->assertSuccessful();
        foreach (Queue::pushed(RenderDocumentPdf::class) as $job) {
            app()->call([$job, 'handle']);
        }
    };
    $this->notice = fn (): string => json_decode((string) CompanyContext::run($this->company->id, fn () => DB::table('proposals')
        ->where('subject_id', $this->export)->value('payload')), true)['text'];
});

afterEach(fn () => File::deleteDirectory(config('files.root')));

/** Číslo, DUZP a doplněk za měsíc z tabulky dokladů. @return list<list<string>> */
function packedDocuments(array $entries): array
{
    return array_map(fn (array $row) => [$row[0], $row[1], $row[8]], packRows($entries['vydane-doklady.csv']));
}

/** @return list<array{string, string, list<string>}> zapsaný obsah balíku: druh, ID a co chybí */
function packedItems(Company $company, string $export): array
{
    return CompanyContext::run($company->id, fn () => DB::table('company_export_items')->where('export_id', $export)->orderBy('item_type')->get()
        ->map(fn (object $row) => [$row->item_type, $row->item_id, json_decode($row->missing, true)])->all());
}

/** @return list<list<string>> řádky tabulky bez hlavičky, přečtené jako v českém Excelu */
function packRows(string $csv): array
{
    expect(substr($csv, 0, 3))->toBe("\xEF\xBB\xBF")->and(substr($csv, -2))->toBe("\r\n");
    $lines = explode("\r\n", substr($csv, 3, -2));

    return array_map(fn (string $line) => str_getcsv($line, ';', '"', ''), array_slice($lines, 1));
}

it('měsíc s fakturou, dobropisem a účtenkou: PDF, ISDOC, dvě tabulky a fotka', function () {
    $invoice = ($this->invoice)('2026-10-05');
    $vat = GoldenTotals::all()['payer-net']['input'];
    $vat['lines'][0] = [...$vat['lines'][0], 'quantity' => '3.000', 'unit_price' => 12345];
    $paid = ($this->invoice)('2026-10-06', $vat);
    expect(($this->run)(new RecordManualPayment($paid))->ok())->toBeTrue();
    $credit = CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);
    DocumentDrafts::create($this->company);
    $job = Jobs::create($this->company, People::create($this->company, 'Jana Nováková', '+420777123456'), 'Koupelna Nováková', 'Lipová 12, Brno');
    ($this->receipt)('2026-10-12', ($this->photo)('hornbach'), job: $job);
    ($this->spoken)('2026-10-13', 'Parkovné');
    ($this->render)();
    $this->travelTo('2026-11-02 08:00:00');

    $entries = ($this->pack)('2026-10-31');

    expect(array_keys($entries))->toBe([
        'doklady/2026000001.isdoc', 'doklady/2026000001.pdf', 'doklady/2026000002.isdoc', 'doklady/2026000002.pdf',
        'doklady/D2026000001.isdoc', 'doklady/D2026000001.pdf', 'naklady.csv', 'uctenky/001.png', 'vydane-doklady.csv',
    ]);
    expect($entries['vydane-doklady.csv'])->toContain("Číslo;DUZP;Odběratel;Základ;DPH;Celkem;\"K úhradě\";\"Stav úhrady\";\"Doplněk za měsíc\";Poznámka\r\n")
        ->and(packRows($entries['vydane-doklady.csv']))->toBe([
            // Splatnost je 14 dní od 20. 10., 2. 11. ještě neuplynula. 3 × 123,45 = 370,35 a DPH 21 % na haléře.
            ['2026000001', '05.10.2026', 'Jan Novák', '15130,00', '0,00', '15130,00', '15130,00', 'k úhradě', '', ''],
            ['2026000002', '06.10.2026', 'Jan Novák', '370,35', '77,77', '448,12', '448,12', 'uhrazeno', '', ''],
            ['D2026000001', '20.10.2026', 'Jan Novák', '-650,00', '0,00', '-650,00', '-650,00', '', '', ''],
        ]);
    expect($entries['naklady.csv'])->toContain("Datum;Dodavatel;Popis;Částka;Měna;Zakázka;Doklad;\"Doplněk za měsíc\";Poznámka\r\n")
        ->and(packRows($entries['naklady.csv']))->toBe([
            ['12.10.2026', 'Hornbach Brno', '', '1234,50', 'CZK', 'Koupelna Nováková', 'uctenky/001.png', '', ''],
            ['13.10.2026', '', 'Parkovné', '200,05', 'CZK', 'režie', 'bez dokladu', '', ''],
        ]);
    expect($entries['uctenky/001.png'])->toBe(FileFixtures::png('hornbach'))
        ->and($entries['doklady/2026000001.pdf'])->toStartWith('%PDF')
        ->and($entries['doklady/D2026000001.isdoc'])->toContain('<ID>D2026000001</ID>')
        ->and(($this->notice)())->toBe('Poslat balík pro účetní za říjen 2026 na jana@ucto.cz (Jana Účetní)? Odkaz v e-mailu bude platit 14 dní.');
});

it('hotovost: „Celkem“ je částka dokladu, „K úhradě“ kolik se platí po zaokrouhlení, i u dobropisu', function () {
    $input = GoldenTotals::all()['payer-net']['input'];
    $input['lines'][0] = [...$input['lines'][0], 'quantity' => '3.000', 'unit_price' => 12345];
    $invoice = ($this->invoice)('2026-10-06', [...$input, 'payment_method' => 'cash']);
    // Zbudou 2 kusy za 298,75, tedy 299 Kč hotově: vrací se 448 − 299 = 149 Kč.
    $credit = CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(1, '1')], -14900);
    expect($credit->ok())->toBeTrue((string) $credit->reason);

    $rows = packRows(($this->pack)('2026-10-01')['vydane-doklady.csv']);

    expect(array_map(fn (array $row) => [$row[0], $row[5], $row[6]], $rows))->toBe([
        ['2026000001', '448,12', '448,00'], ['D2026000001', '-149,37', '-149,00'],
    ]);
});

it('do balíku patří jen doklady a náklady s datem v měsíci, od prvního do posledního dne', function () {
    $this->travelTo('2026-11-15 10:00:00');
    foreach (['2026-09-30', '2026-10-01', '2026-10-31', '2026-11-01'] as $day) {
        ($this->invoice)($day);
        ($this->spoken)($day, "Nákup {$day}");
    }

    $entries = ($this->pack)('2026-10-15');

    expect(array_column(packRows($entries['vydane-doklady.csv']), 1))->toBe(['01.10.2026', '31.10.2026'])
        ->and(array_column(packRows($entries['naklady.csv']), 0))->toBe(['01.10.2026', '31.10.2026']);
});

it('účtenka s nejasným datem je v měsíci, kdy byla zapsaná, podle dne v pásmu firmy', function () {
    // 31. 10. ve 23:30 UTC je v Praze už 1. 11.
    $this->travelTo('2026-10-31 22:30:00');
    ($this->receipt)(null, ($this->photo)('rijen'), supplier: 'Říjnová');
    $this->travelTo('2026-10-31 23:30:00');
    ($this->receipt)(null, ($this->photo)('listopad'), supplier: 'Listopadová');
    $this->travelTo('2026-12-01 08:00:00');

    expect(array_map(fn (array $row) => [$row[0], $row[1], $row[8]], packRows(($this->pack)('2026-10-01')['naklady.csv'])))->toBe([['', 'Říjnová', 'chybí datum']])
        ->and(array_map(fn (array $row) => [$row[0], $row[1], $row[8]], packRows(($this->pack)('2026-11-01')['naklady.csv'])))->toBe([['', 'Listopadová', 'chybí datum']]);
});

it('zrušený náklad ani jeho fotka v balíku nejsou; měsíc jen s ním je prázdný', function () {
    $cancelled = ($this->receipt)('2026-10-12', ($this->photo)('omyl'));
    expect(($this->run)(new CancelCost($cancelled))->ok())->toBeTrue()
        ->and(($this->start)('2026-10-01')->data['code'])->toBe(AccountantPack::EMPTY_MONTH);
    ($this->spoken)('2026-10-13', 'Parkovné');

    $entries = ($this->pack)('2026-10-01');

    expect(array_keys($entries))->toBe(['naklady.csv', 'vydane-doklady.csv'])
        ->and(array_column(packRows($entries['naklady.csv']), 2))->toBe(['Parkovné'])
        ->and(packRows($entries['vydane-doklady.csv']))->toBe([]);
});

it('prázdný a budoucí měsíc balík nemá a řekne proč; nic nevznikne', function () {
    $empty = ($this->start)('2026-09-10');
    $future = ($this->start)('2026-11-01');

    expect($empty->ok())->toBeFalse()->and($empty->data['code'])->toBe(AccountantPack::EMPTY_MONTH)
        ->and($empty->reason)->toBe('Za září 2026 nejsou žádné vystavené doklady ani náklady, balík pro účetní by byl prázdný.')
        ->and($future->ok())->toBeFalse()->and($future->data['code'])->toBe(AccountantPack::FUTURE_MONTH)
        ->and($future->reason)->toBe('Balík pro účetní za listopad 2026 připravit nejde, ten měsíc ještě nezačal.');
    Queue::assertNotPushed(BuildExport::class);
    expect(CompanyContext::run($this->company->id, fn () => DB::table('company_exports')->count()))->toBe(0);
});

it('doklady ani náklady cizí firmy v balíku nejsou a měsíc jen s nimi je prázdný', function () {
    $other = GoldenDocuments::company(false);
    CreditNotes::invoice($other, [...CreditNotes::INVOICE, 'taxable_date' => '2026-10-05']);
    app(Actions::class)->run(Actor::tradesman($other->id, Proposals::tradesman($other)), new RecordCost(
        CostOrigin::Spoken, null, null, null, '2026-10-13', 20005, 'CZK', null, [], 'Cizí nákup',
    ));
    expect(($this->start)('2026-10-01')->data['code'])->toBe(AccountantPack::EMPTY_MONTH);
    ($this->spoken)('2026-10-13', 'Vlastní nákup');

    $entries = ($this->pack)('2026-10-01');

    expect(packRows($entries['vydane-doklady.csv']))->toBe([])
        ->and(array_column(packRows($entries['naklady.csv']), 2))->toBe(['Vlastní nákup']);
});

it('doklad za měsíc, za který už balík odešel, jde do dalšího jako doplněk, a jen do jednoho', function () {
    ($this->invoice)('2026-10-05');
    $this->travelTo('2026-11-01 06:00:00');
    ($this->sent)('2026-10-01');
    $this->travelTo('2026-11-20 10:00:00');
    ($this->invoice)('2026-10-30');
    ($this->invoice)('2026-11-10');
    // Září nikdo nebalil: jeho doklad doplněk není.
    ($this->invoice)('2026-09-10');
    $this->travelTo('2026-12-01 06:00:00');

    $november = ($this->sent)('2026-11-01');
    // Znovu složený balík téhož měsíce doplněk neztratí.
    $this->travelTo('2026-12-02 06:00:00');
    $again = ($this->pack)('2026-11-01');
    ($this->spoken)('2026-12-01', 'Parkovné');
    $this->travelTo('2027-01-01 06:00:00');
    $december = ($this->pack)('2026-12-01');

    $rows = [['2026000002', '30.10.2026', 'říjen 2026'], ['2026000003', '10.11.2026', '']];
    expect(packedDocuments($november))->toBe($rows)->and(packedDocuments($again))->toBe($rows)->and(packedDocuments($december))->toBe([])
        ->and($november)->toHaveKeys(['doplnek/2026000002.isdoc', 'doklady/2026000003.isdoc'])->not->toHaveKey('doklady/2026000002.isdoc');
});

it('znovu složený balík vlastního měsíce doklad obsahuje, další ho už jako doplněk nenese', function () {
    ($this->invoice)('2026-10-05');
    $this->travelTo('2026-11-01 06:00:00');
    ($this->sent)('2026-10-01');
    $this->travelTo('2026-11-03 10:00:00');
    ($this->invoice)('2026-10-30');
    ($this->invoice)('2026-11-02');
    $this->travelTo('2026-11-03 11:00:00');

    expect(packRows(($this->sent)('2026-10-01')['vydane-doklady.csv']))->toHaveCount(2);
    $this->travelTo('2026-12-01 06:00:00');
    expect(array_column(packRows(($this->pack)('2026-11-01')['vydane-doklady.csv']), 1))->toBe(['02.11.2026']);
});

it('listopad složený až po prosinci doplněk nezopakuje a znovu složený prosinec ho neztratí', function () {
    ($this->invoice)('2026-10-05');
    $this->travelTo('2026-11-01 06:00:00');
    ($this->sent)('2026-10-01');
    $this->travelTo('2026-11-20 10:00:00');
    ($this->invoice)('2026-10-30');
    ($this->invoice)('2026-11-10');
    $this->travelTo('2027-01-01 06:00:00');
    $december = ($this->sent)('2026-12-01');
    $this->travelTo('2027-01-02 06:00:00');
    $november = ($this->pack)('2026-11-01');
    $again = ($this->pack)('2026-12-01');

    $supplement = [['2026000002', '30.10.2026', 'říjen 2026']];
    expect(packedDocuments($december))->toBe($supplement)->and(packedDocuments($again))->toBe($supplement)
        ->and(packedDocuments($november))->toBe([['2026000003', '10.11.2026', '']]);
});

it('neúplný doklad se zabalí s tím, co má, tabulka řekne, co chybí, a v dalším balíku už není', function (?string $damage, bool $rendered, array $missing, array $files) {
    $invoice = ($this->invoice)('2026-10-05');
    $rendered && ($this->render)();
    $damage === null || DB::connection(Connections::OWNER)->transaction(function ($owner) use ($damage, $invoice): void {
        $owner->statement('set local session_replication_role = replica');
        expect($owner->update("update documents set {$damage} where id = ?", [$invoice]))->toBe(1);
    });
    $this->travelTo('2026-11-01 06:00:00');
    $october = ($this->sent)('2026-10-01', render: false);
    $notice = ($this->notice)();
    $recorded = packedItems($this->company, $this->export);
    $gaps = CompanyContext::run($this->company->id, fn () => PackGaps::of(CompanyExport::query()->findOrFail($this->export)));
    $this->travelTo('2026-11-02 06:00:00');
    ($this->spoken)('2026-11-02', 'Parkovné');
    $this->travelTo('2026-12-01 06:00:00');

    $row = packRows($october['vydane-doklady.csv'])[0];
    expect([$row[0], $row[1], $row[9]])->toBe(['2026000001', '05.10.2026', 'chybí '.implode(', ', $missing)])
        ->and($recorded)->toBe([['document', $invoice, $missing]])
        ->and($gaps)->toBe(['doklad 2026000001: chybí '.implode(', ', $missing)])
        ->and(array_values(array_filter(array_keys($october), fn (string $name) => str_starts_with($name, 'doklady/'))))->toBe($files)
        ->and($notice)->toContain('Něco v balíku chybí, seznam je v něm přiložený.')
        ->and(packedDocuments(($this->pack)('2026-11-01', render: $damage === null)))->toBe([])
        // Celý ho dá znovu složený balík jeho měsíce.
        ->and(packRows(($this->pack)('2026-10-01', render: false)['vydane-doklady.csv'])[0][9])->toBe($damage === null ? '' : 'chybí '.implode(', ', $missing));
})->with([
    'bez PDF' => [null, false, ['PDF'], ['doklady/2026000001.isdoc']],
    'bez ISDOC' => ["totals = totals - 'lines'", true, ['ISDOC'], ['doklady/2026000001.pdf']],
    'bez souborů i údajů: zbude řádek s číslem' => ["totals = totals - 'lines' - 'total'", false, ['ISDOC', 'PDF', 'údaje'], []],
]);

it('účtenka za měsíc, za který už balík odešel, jde do dalšího jako doplněk, a jen do jednoho', function () {
    ($this->spoken)('2026-10-13', 'Parkovné');
    $this->travelTo('2026-11-01 06:00:00');
    ($this->sent)('2026-10-01');
    $this->travelTo('2026-11-20 10:00:00');
    ($this->receipt)('2026-10-30', ($this->photo)('pozdni'));
    ($this->receipt)('2026-11-10', ($this->photo)('listopad'), supplier: 'Stavebniny');
    // Září nikdo nebalil: jeho účtenka doplněk není.
    ($this->spoken)('2026-09-10', 'Září');
    $this->travelTo('2026-12-01 06:00:00');

    $november = ($this->sent)('2026-11-01');
    $again = ($this->pack)('2026-11-01');
    ($this->spoken)('2026-12-01', 'Prosinec');
    $this->travelTo('2027-01-01 06:00:00');
    $december = ($this->pack)('2026-12-01');

    $rows = [
        ['30.10.2026', 'Hornbach Brno', '', '1234,50', 'CZK', 'režie', 'doplnek/uctenky/001.png', 'říjen 2026', ''],
        ['10.11.2026', 'Stavebniny', '', '1234,50', 'CZK', 'režie', 'uctenky/002.png', '', ''],
    ];
    expect(packRows($november['naklady.csv']))->toBe($rows)->and(packRows($again['naklady.csv']))->toBe($rows)
        ->and($november['doplnek/uctenky/001.png'])->toBe(FileFixtures::png('pozdni'))
        ->and(array_column(packRows($december['naklady.csv']), 2))->toBe(['Prosinec']);
});

it('náklad bez data zapsaný až po odeslaném balíku běžícího měsíce je v dalším jako doplněk a řekne, že datum chybí', function () {
    ($this->spoken)('2026-10-13', 'Parkovné');
    ($this->sent)('2026-10-01');
    $this->travelTo('2026-10-25 10:00:00');
    $undated = ($this->receipt)(null, ($this->photo)('bez-data'));
    $this->travelTo('2026-12-01 06:00:00');

    expect(array_map(fn (array $row) => [$row[0], $row[7], $row[8]], packRows(($this->pack)('2026-11-01')['naklady.csv'])))->toBe([['', 'říjen 2026', 'chybí datum']])
        ->and(packedItems($this->company, $this->export))->toBe([['cost', $undated, ['datum']]]);
});

it('doklad vystavený před balíkem, který v něm přesto není, se neztratí', function () {
    ($this->invoice)('2026-10-05');
    $this->travelTo('2026-11-01 06:00:00');
    ($this->sent)('2026-10-01');
    // Vystavení začalo dřív, ale commitlo se až po čtení balíku.
    $this->travelTo('2026-11-01 05:59:00');
    ($this->invoice)('2026-10-31');
    $this->travelTo('2026-12-01 06:00:00');

    expect(packedDocuments(($this->pack)('2026-11-01')))->toBe([['2026000002', '31.10.2026', 'říjen 2026']]);
});

it('dobropis vystavený po odeslaném balíku běžícího měsíce je v dalším jako doplněk se zápornou částkou', function () {
    $invoice = ($this->invoice)('2026-10-05');
    ($this->sent)('2026-10-01');
    $this->travelTo('2026-10-25 10:00:00');
    expect(CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000)->ok())->toBeTrue();
    $this->travelTo('2026-12-01 06:00:00');

    $entries = ($this->pack)('2026-11-01');

    expect(packRows($entries['vydane-doklady.csv']))->toBe([['D2026000001', '25.10.2026', 'Jan Novák', '-650,00', '0,00', '-650,00', '-650,00', '', 'říjen 2026', '']])
        ->and($entries)->toHaveKeys(['doplnek/D2026000001.pdf', 'doplnek/D2026000001.isdoc']);
});

it('neúspěšný balík nic nezabalil: jeho měsíc doplněk nedává a obsah nemá', function () {
    ($this->invoice)('2026-10-05');
    $this->travelTo('2026-11-01 06:00:00');
    $failed = (string) ($this->start)('2026-10-01')->data['export_id'];
    (new BuildExport($this->company->id, $failed))->failed(new RuntimeException('disk'));
    ($this->invoice)('2026-11-01');
    $this->travelTo('2026-12-01 06:00:00');

    expect(packedDocuments(($this->pack)('2026-11-01')))->toBe([['2026000002', '01.11.2026', '']])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('company_export_items')->pluck('export_id')->all()))->toBe([$this->export]);
});

it('obsah balíku je zapsaný s ním, cizí firma ho nevidí a mimo akci ho nikdo nezapíše', function () {
    $invoice = ($this->invoice)('2026-10-05');
    ($this->pack)('2026-10-01');
    $items = fn (string $company) => CompanyContext::run($company, fn () => DB::table('company_export_items')->get(['company_id', 'export_id', 'item_type', 'item_id'])->map(fn (object $row) => (array) $row)->all());
    $row = ['company_id' => $this->company->id, 'export_id' => $this->export, 'item_type' => 'document', 'item_id' => $invoice];

    expect($items($this->company->id))->toBe([$row])
        ->and($items(GoldenDocuments::company(false)->id))->toBe([])
        ->and(fn () => CompanyContext::run($this->company->id, fn () => DB::table('company_export_items')->insert([...$row, 'id' => (string) Str::uuid7(), 'item_id' => (string) Str::uuid7()])))
        ->toThrow(QueryException::class);
});

it('po výmazu zákazníka nese doklad dál odběratele a náklad jen neutrální název zakázky', function () {
    $invoice = ($this->invoice)('2026-10-05');
    $job = DocumentDrafts::load($this->company, $invoice)->job_id;
    ($this->receipt)('2026-10-12', ($this->photo)('hornbach'), job: $job);
    ($this->render)();
    $erased = CompanyActions::run($this->company, new ErasePerson(Jobs::load($this->company, $job)->customer_person_id), actor: $this->owner);
    expect($erased->ok())->toBeTrue((string) $erased->reason);

    $entries = ($this->pack)('2026-10-01');

    expect(array_column(packRows($entries['vydane-doklady.csv']), 2))->toBe(['Jan Novák'])
        ->and(array_column(packRows($entries['naklady.csv']), 5))->toBe(['Zakázka'])
        ->and(array_keys($entries))->toBe(['doklady/2026000001.isdoc', 'doklady/2026000001.pdf', 'naklady.csv', 'uctenky/001.png', 'vydane-doklady.csv']);
});

it('fotka, kterou nejde přečíst, balík nezastaví: řekne to tabulka, co-chybi.txt i oznámení', function () {
    ($this->receipt)('2026-10-12', ($this->photo)('ztracena'));
    ($this->receipt)('2026-10-14', ($this->photo)('dobra'));
    DB::connection(Connections::OWNER)->table('file_objects')->where('sha256', hash('sha256', FileFixtures::png('ztracena')))->update(['scan_status' => 'infected']);

    $entries = ($this->pack)('2026-10-01');

    expect(array_keys($entries))->toBe(['co-chybi.txt', 'naklady.csv', 'uctenky/002.png', 'vydane-doklady.csv'])
        ->and(array_column(packRows($entries['naklady.csv']), 6))->toBe(['', 'uctenky/002.png'])
        ->and(array_column(packRows($entries['naklady.csv']), 8))->toBe(['chybí fotka', ''])
        ->and($entries['co-chybi.txt'])->toContain('uctenky/001.png: Fotka se ještě kontroluje, nebo ji nejde přečíst.')
        ->and(($this->notice)())->toBe('Poslat balík pro účetní za říjen 2026 na jana@ucto.cz (Jana Účetní)? Odkaz v e-mailu bude platit 14 dní.'
            .' Balík vznikl před koncem měsíce, je v něm jen to, co bylo do té doby zapsané. Něco v balíku chybí, seznam je v něm přiložený.');
});

it('balík, export všech dat a balík jiného měsíce na sebe nečekají, týž balík podruhé nevznikne', function () {
    ($this->spoken)('2026-10-13', 'Parkovné');
    ($this->spoken)('2026-09-13', 'Parkovné');
    $october = ($this->start)('2026-10-01');

    expect(($this->start)('2026-10-20')->data)->toMatchArray(['export_id' => $october->data['export_id'], 'started' => false])
        ->and(($this->start)('2026-09-01')->data['started'])->toBeTrue()
        ->and(($this->run)(new StartExport)->data['started'])->toBeTrue()
        ->and(($this->run)(new StartExport)->data['started'])->toBeFalse();
});

it('export všech dat měsíc nezná a tiše ho nezahodí', function () {
    expect(fn () => ($this->run)(new StartExport(month: LocalDate::fromString('2026-10-01'))))->toThrow(LogicException::class, 'bez období');
});

it('neúspěch: oznámení řekne, který balík se nepodařilo připravit', function () {
    ($this->spoken)('2026-10-13', 'Parkovné');
    $this->export = (string) ($this->start)('2026-10-01')->data['export_id'];

    (new BuildExport($this->company->id, $this->export))->failed(new RuntimeException('disk'));
    app()->call([new BuildExport($this->company->id, $this->export), 'handle']);

    expect(($this->notice)())->toBe('Balík pro účetní za říjen 2026 se nepodařilo připravit. Zkus to prosím znovu.');
});

it('tabulka: částky na haléř, neznámá prázdná a cizí text Excel nespustí jako vzorec', function () {
    expect(array_map(CsvFile::money(...), [0, 5, -5, 100, -65000, 9007199254740991, null]))->toBe(['0,00', '0,05', '-0,05', '1,00', '-650,00', '90071992547409,91', ''])
        ->and(array_map(CsvFile::text(...), ['=1+1', '+420777', '-x', '@SUM(A1)', ' =2', 'Žižka; syn', null]))->toBe(["'=1+1", "'+420777", "'-x", "'@SUM(A1)", "'=2", 'Žižka; syn', ''])
        ->and(CsvFile::of(['A'], [['Žižka; "syn"']]))->toBe("\xEF\xBB\xBFA\r\n\"Žižka; \"\"syn\"\"\"\r\n");
});
