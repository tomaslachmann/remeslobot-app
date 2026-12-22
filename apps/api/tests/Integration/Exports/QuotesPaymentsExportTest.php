<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\Parts\Payments\PaymentsPart;
use App\Domain\Exports\Parts\Quotes\QuotesPart;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Quotes;
use Tests\Support\Rules;

uses(CleanDatabase::class);

/*
 * Nabídky a platby v exportu „Odnes si všechno“ (#1622, díl 1): tvar podle `docs/architektura/export-dat.md`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | přijatá nabídka s neodeslanou úpravou | obě verze s položkami, přijatá je číslo 1 |
 * | koncept s položkou z ceníku | verze bez `sent_at`, položka odkazuje do ceníku |
 * | odmítnutá nabídka | důvod zákazníka v `decline_reason` |
 * | odmítnutá nabídka vymazaného zákazníka | důvod v exportu není |
 * | zapsaná a stornovaná platba | obě, stornovaná s `reversed_at`; doklad s číslem, pod kterým je v archivu |
 * | doklad s nečitelným číslem | platba v exportu je, číslo prázdné |
 * | platba rozdělená na dva doklady | u každého dokladu jeho díl, ne celá platba |
 * | cizí firma | nic |
 * | víc nabídek a plateb | verze, položky a alokace jedním dotazem na dávku |
 * | adresy v obou souborech | jen druhy záznamů, které Šuplík zná |
 */

beforeEach(function () {
    $this->travelTo('2026-11-20 09:00:00');
    config(['files.root' => sys_get_temp_dir().'/quotes-payments-export-'.Str::uuid7()]);
    FileFixtures::bindRetention();
    Queue::fake([RenderDocumentPdf::class, ScanFileObject::class]);
    ['company' => $companyId, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
    $this->owner = Actor::tradesman($this->company->id, $this->user->id);
});

afterEach(fn () => File::deleteDirectory(config('files.root')));

/** @return list<array<string, mixed>> záznamy souboru `$file`, jak je zapíše část `$part` */
function partRecords(Company $company, string $part, string $file): array
{
    $export = (string) Str::uuid7();
    $store = app(ArchiveStore::class);
    $archive = $store->begin($company->id, $export);
    app($part)->write(Actor::system($company->id), $archive);
    expect($archive->missingCount())->toBe(0);
    $store->publish($company->id, $export, $archive, now()->addDay());
    $zip = new ZipArchive;
    expect($zip->open((string) $store->find($company->id, $export), ZipArchive::CHECKCONS))->toBeTrue()
        ->and($zip->numFiles)->toBe(1);

    return json_decode((string) $zip->getFromName($file), true, flags: JSON_THROW_ON_ERROR);
}

/** Akce, která musí projít. */
function done(Company $company, object $action, ?Actor $actor = null): array
{
    $result = CompanyActions::run($company, $action, actor: $actor ?? Rules::tradesman($company));
    expect($result->ok())->toBeTrue($action::class.': '.$result->reason);

    return $result->data;
}

/** Odeslaná nabídka, kterou zákazník přes svůj odkaz odmítl slovy `$reason`; vrátí nabídku a zákazníka. */
function declinedQuote(Company $company, string $reason): array
{
    $quote = Quotes::create($company);
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $job = Quotes::load($company, $quote)->job_id;
    $person = Jobs::load($company, $job)->customer_person_id;
    $links = app(PortalLinks::class);
    $token = $links->issue(Rules::tradesman($company), $job, $person);
    $customer = CompanyContext::run($company->id, fn () => $links->actor($links->open($token) ?? throw new LogicException('Odkaz neplatí.')));
    expect(app(Actions::class)->run($customer, new DeclineQuote($quote, Quotes::revision($company, $quote)->id, $reason, 2))->ok())->toBeTrue();

    return [$quote, $person];
}

it('nabídky: přijatá s neodeslanou úpravou má obě verze a položky v haléřích', function () {
    $quote = Quotes::create($this->company);
    expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $this->travel(2)->days();
    done($this->company, new EditQuote($quote, 2, Quotes::content('Nový vinyl')));
    Quotes::setState($this->company, $quote, 'accepted');
    $job = Quotes::load($this->company, $quote)->job_id;

    $records = partRecords($this->company, QuotesPart::class, 'quotes.json');

    expect($records)->toHaveCount(1)
        ->and(array_keys($records[0]))->toBe(['address', 'job', 'state', 'accepted_revision_no', 'accepted_at', 'decline_reason', 'revisions', 'created_at'])
        ->and($records[0])->toMatchArray(['address' => "quotes/{$quote}", 'job' => "jobs/{$job}", 'state' => 'accepted', 'accepted_revision_no' => 1, 'decline_reason' => null, 'created_at' => '2026-11-20T10:00:00+01:00'])
        ->and($records[0]['accepted_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+01:00$/')
        ->and($records[0]['revisions'][0])->toBe([
            'revision_no' => 1, 'sent_at' => '2026-11-20T10:00:00+01:00', 'price_basis' => 'net', 'payment_method' => 'cashless', 'taxable_date' => '2026-11-05',
            'valid_until' => '2026-12-05', 'currency' => 'CZK', 'base' => 700000, 'vat' => 0, 'total' => 700000, 'cash_rounding' => 0, 'payable' => 700000,
            'lines' => [[
                'position' => 1, 'name' => 'Pokládka vinylu', 'quantity' => '20.000', 'unit' => 'square_metre', 'unit_price' => 35000, 'vat_mode' => 'non_payer',
                'vat_code' => null, 'vat_rate_bp' => 0, 'vat_estimated' => false, 'origin' => 'said', 'price_list_item' => null,
            ]],
        ])
        ->and($records[0]['revisions'][1])->toMatchArray(['revision_no' => 2, 'sent_at' => null])
        ->and(array_column($records[0]['revisions'][1]['lines'], 'name'))->toBe(['Nový vinyl']);
});

it('nabídky: koncept je v exportu taky, položka z ceníku na něj odkazuje a položky jdou v pořadí', function () {
    $item = PriceList::item($this->company);
    $job = Jobs::create($this->company, People::create($this->company, 'Jan Novák', '777123456'));
    $quote = done($this->company, new CreateQuote($job, new QuoteContent([
        new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'non_payer', null, 'price_list', $item),
        new QuoteLine('Lišty', '12.500', Unit::Metre, 9000, 'non_payer', null, 'said'),
    ], 'net', '2026-11-05')))['quote_id'];

    $record = partRecords($this->company, QuotesPart::class, 'quotes.json')[0];

    expect($record)->toMatchArray(['address' => "quotes/{$quote}", 'state' => 'draft', 'accepted_revision_no' => null, 'accepted_at' => null])
        ->and($record['revisions'])->toHaveCount(1)
        ->and($record['revisions'][0])->toMatchArray(['sent_at' => null, 'valid_until' => null, 'payable' => 812500])
        ->and(array_map(fn (array $line) => [$line['position'], $line['name'], $line['quantity'], $line['price_list_item']], $record['revisions'][0]['lines']))
        ->toBe([[1, 'Pokládka vinylu', '20.000', "price_list/{$item}"], [2, 'Lišty', '12.500', null]]);
});

it('nabídky: důvod odmítnutí je v exportu, po výmazu zákazníka už ne', function () {
    [$quote, $person] = declinedQuote($this->company, 'Švagr Horák to udělá levněji.');
    $read = fn (): array => partRecords($this->company, QuotesPart::class, 'quotes.json')[0];
    expect($read())->toMatchArray(['address' => "quotes/{$quote}", 'state' => 'declined', 'decline_reason' => 'Švagr Horák to udělá levněji.']);

    done($this->company, new ErasePerson($person));

    expect($read())->toMatchArray(['address' => "quotes/{$quote}", 'state' => 'declined', 'decline_reason' => null])
        ->and(json_encode($read(), JSON_UNESCAPED_UNICODE))->not->toContain('Horák');
});

it('platby: zapsaná i stornovaná, s dokladem pod číslem z archivu a jménem člena', function () {
    DB::connection(Connections::OWNER)->table('users')->where('id', $this->user->id)->update(['name' => 'Karel Hájek']);
    $invoice = CreditNotes::invoice($this->company);
    $number = CompanyContext::run($this->company->id, fn () => IssuedPayment::numberOf(DocumentDrafts::load($this->company, $invoice)));
    $this->travelTo('2026-11-22 09:00:00');
    $kept = done($this->company, new RecordManualPayment($invoice, 500000), $this->owner)['payment_id'];
    $this->travelTo('2026-11-23 09:00:00');
    $reversed = done($this->company, new RecordManualPayment($invoice, 100000), $this->owner)['payment_id'];
    done($this->company, new ReversePayment($reversed), $this->owner);

    $records = partRecords($this->company, PaymentsPart::class, 'payments.json');

    expect($number)->toMatch('/^[0-9]{10}$/')
        ->and(array_keys($records[0]))->toBe(['address', 'source', 'amount', 'currency', 'paid_on', 'documents', 'member', 'told_at', 'reversed_at', 'reversed_by_member', 'created_at'])
        ->and($records[0])->toMatchArray([
            'address' => "payments/{$kept}", 'source' => 'manual', 'amount' => 500000, 'currency' => 'CZK', 'paid_on' => '2026-11-22',
            'documents' => [['document' => "invoices/{$invoice}", 'number' => $number, 'amount' => 500000]],
            'member' => 'Karel Hájek', 'reversed_at' => null, 'reversed_by_member' => null,
        ])
        ->and($records[0]['told_at'])->toMatch('/^2026-11-\d{2}T\d{2}:\d{2}:\d{2}\+01:00$/')
        ->and($records[1])->toMatchArray(['address' => "payments/{$reversed}", 'amount' => 100000, 'member' => 'Karel Hájek', 'reversed_by_member' => 'Karel Hájek'])
        ->and($records[1]['reversed_at'])->toMatch('/^2026-11-\d{2}T\d{2}:\d{2}:\d{2}\+01:00$/');
});

it('platby: doklad s nečitelným číslem platbu nezdrží, číslo je prázdné', function () {
    $invoice = CreditNotes::invoice($this->company);
    $payment = done($this->company, new RecordManualPayment($invoice, 500000), $this->owner)['payment_id'];
    DB::connection(Connections::OWNER)->transaction(function ($owner) use ($invoice): void {
        $owner->statement('set local session_replication_role = replica');
        expect($owner->update("update documents set doc_type = 'unknown_type' where id = ?", [$invoice]))->toBe(1);
    });

    $records = partRecords($this->company, PaymentsPart::class, 'payments.json');

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray(['address' => "payments/{$payment}", 'documents' => [['document' => "invoices/{$invoice}", 'number' => null, 'amount' => 500000]]]);
});

it('platby: platba rozdělená na dva doklady nese u každého jeho díl, ne celou částku', function () {
    $invoices = [CreditNotes::invoice($this->company), CreditNotes::invoice($this->company)];
    sort($invoices);
    $payment = (string) Str::uuid7();
    // Platby z banky zatím nic nezapisuje (#1527) a ruční má jednu alokaci, proto přímo do tabulek mimo triggery.
    DB::connection(Connections::OWNER)->transaction(function ($owner) use ($invoices, $payment): void {
        $owner->statement('set local session_replication_role = replica');
        $row = ['company_id' => $this->company->id, 'created_at' => now(), 'updated_at' => now()];
        $owner->table('payments')->insert([...$row, 'id' => $payment, 'source' => 'bank', 'amount' => 300000, 'currency' => 'CZK', 'paid_on' => '2026-11-21']);
        foreach ([100000, 200000] as $index => $amount) {
            $owner->table('payment_allocations')->insert([...$row, 'id' => (string) Str::uuid7(), 'payment_id' => $payment, 'document_id' => $invoices[$index], 'amount' => $amount]);
        }
    });

    $records = partRecords($this->company, PaymentsPart::class, 'payments.json');

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray(['address' => "payments/{$payment}", 'source' => 'bank', 'amount' => 300000, 'member' => null])
        ->and(array_map(fn (array $document) => [$document['document'], $document['amount']], $records[0]['documents']))
        ->toBe([["invoices/{$invoices[0]}", 100000], ["invoices/{$invoices[1]}", 200000]]);
});

it('cizí firma: její nabídky ani platby v exportu nejsou', function () {
    ['company' => $foreignId, 'user' => $foreignUser] = CompanyDetailsApi::owner($this);
    $foreign = Companies::find($foreignId);
    Quotes::create($foreign);
    done($foreign, new RecordManualPayment(CreditNotes::invoice($foreign), 500000), Actor::tradesman($foreign->id, $foreignUser->id));

    expect(partRecords($foreign, QuotesPart::class, 'quotes.json'))->toHaveCount(1)
        ->and(partRecords($foreign, PaymentsPart::class, 'payments.json'))->toHaveCount(1)
        ->and(partRecords($this->company, QuotesPart::class, 'quotes.json'))->toBe([])
        ->and(partRecords($this->company, PaymentsPart::class, 'payments.json'))->toBe([]);
});

it('verze, položky, vymazaní zákazníci, alokace a doklady se čtou po dávce, ne dotazem na záznam', function () {
    Quotes::create($this->company, '777111111');
    Quotes::create($this->company, '777222222');
    $invoice = CreditNotes::invoice($this->company);
    done($this->company, new RecordManualPayment($invoice, 100000), $this->owner);
    done($this->company, new RecordManualPayment(CreditNotes::invoice($this->company), 200000), $this->owner);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $quotes = partRecords($this->company, QuotesPart::class, 'quotes.json');
    $payments = partRecords($this->company, PaymentsPart::class, 'payments.json');

    $reads = fn (string $table): int => count(array_filter($queries, fn (string $sql) => str_contains($sql, "from \"{$table}\"")));
    expect($quotes)->toHaveCount(2)->and($payments)->toHaveCount(2)
        ->and(array_column($payments, 'amount'))->toBe([100000, 200000])
        ->and([$reads('quote_revisions'), $reads('quote_lines'), $reads('jobs'), $reads('payment_allocations'), $reads('documents'), $reads('users')])->toBe([1, 1, 1, 1, 1, 1]);
});

it('adresy v nabídkách a platbách jsou jen druhů záznamů, které Šuplík zná', function () {
    $item = PriceList::item($this->company);
    $job = Jobs::create($this->company, People::create($this->company, 'Jan Novák', '777123456'));
    done($this->company, new CreateQuote($job, new QuoteContent([new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'non_payer', null, 'price_list', $item)], 'net', '2026-11-05')));
    done($this->company, new RecordManualPayment(CreditNotes::invoice($this->company), 500000), $this->owner);
    $quote = partRecords($this->company, QuotesPart::class, 'quotes.json')[0];
    $payment = partRecords($this->company, PaymentsPart::class, 'payments.json')[0];

    $addresses = [$quote['address'], $quote['job'], $quote['revisions'][0]['lines'][0]['price_list_item'], $payment['address'], $payment['documents'][0]['document']];

    expect(array_map(fn (string $address) => RecordAddress::parse($address)->kind, $addresses))->toBe(['quotes', 'jobs', 'price_list', 'payments', 'invoices'])
        ->each->toBeIn(app(RecordKinds::class)->names());
});
