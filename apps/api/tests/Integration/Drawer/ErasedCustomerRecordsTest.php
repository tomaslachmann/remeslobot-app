<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Drawer\Records\OfferedRecords;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\RecordTotal;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Quotes;

/*
 * Doklady, platby a nabídky vymazaného zákazníka v šuplíku (#297, zásada „co zůstalo, Bára sama nepoužívá“): řemeslník je
 * v aplikaci vidí dál, Bára je sama nenajde. Rozhoduje výmaz zákazníka, ne text dokladu. Testy čtou registr šuplíku za
 * Báru a za řemeslníka; aplikace přes něj záznamy jen vypisuje (hledání v Šuplíku je tah Báry a seznam dokladů hledání
 * nemá), takže řemeslník doklad vymazaného dohledá procházením seznamu, ne jménem.
 *
 * | Situace | Bára | Registr za řemeslníka (aplikace) |
 * |---|---|---|
 * | výpis faktur, dobropisů, plateb a nabídek (i podle zakázky a zákazníka) | bez vymazaného | všechno |
 * | výpis nebo hledání, ve kterém záznamy vymazaného chybí | výsledek nese jejich počet a větu místo „nic takového není“ | počet 0 |
 * | doklad přímo na vymazaného člověka (bez zakázky) | nevypíše | vypíše |
 * | hledání jménem ze snímku faktury | nic | registr najde (aplikace takové hledání nemá) |
 * | hledání celým číslem dokladu | najde ho i s platbou, bez jména odběratele | najde, se jménem |
 * | přečtení podle adresy z hledání | bez jména odběratele a u dobropisu bez důvodu opravy | se jménem i důvodem |
 * | přečtení nabídky podle adresy z dřívějška (číslo nemá) | nic | přečte |
 * | součet `amount_due` | bez vymazaného a s toutéž větou o počtu | úplný, bez poznámky |
 * | součet, do kterého by záznam vymazaného nevstoupil | bez poznámky | bez poznámky |
 * | jiná firma | číslem nic nenajde | nic nevidí |
 */
uses(CleanDatabase::class);

const ERASED_RECORD_KINDS = ['invoices', 'credit_notes', 'payments', 'quotes'];

/*
 * Jan Novák má u jedné zakázky odeslanou nabídku, fakturu 2026000001 na 15 130 Kč, dobropis −650 Kč a platbu 1 000 Kč.
 * Jiný zákazník má fakturu 2026000002 na 15 130 Kč. Novák je pak vymazaný.
 */
beforeEach(function () {
    test()->travelTo(Appointments::at('2026-11-05 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    $this->asApp = Actor::tradesman($this->company->id, $this->owner->id);
    $this->bara = Actor::assistantFor($this->company->id, $this->owner->id);
    $this->job = DocumentDrafts::job($this->company);
    $this->customer = CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', $this->job)->value('customer_person_id'));
    $this->quote = CompanyActions::string(CompanyActions::run($this->company, new CreateQuote($this->job, Quotes::content()))->data['quote_id'] ?? null, 'Nabídka nevznikla.');
    expect(Quotes::run($this->company, SendQuote::direct($this->quote, 1))->ok())->toBeTrue();
    $issue = function (?string $job): string {
        $id = DocumentDrafts::create($this->company, job: $job);
        GoldenDocuments::issue($this->company, $id, CreditNotes::INVOICE);

        return $id;
    };
    $this->invoice = $issue($this->job);
    $credit = CreditNotes::issue($this->company, $this->invoice, [CreditNotes::quantity(2, '1')], -65000);
    $this->credit = CompanyActions::string($credit->data['document_id'] ?? null, 'Dobropis nevznikl: '.$credit->reason);
    expect(CompanyActions::run($this->company, new RecordManualPayment($this->invoice, 100000), actor: $this->asApp)->ok())->toBeTrue();
    $this->payment = CompanyContext::run($this->company->id, fn () => DB::table('payments')->value('id'));
    $this->other = $issue(null);
    $this->in = fn (Closure $read) => CompanyContext::run($this->company->id, fn () => $read(app(RecordKinds::class)));
    $this->ids = fn (RecordPage $page): array => array_map(fn (RecordRow $row) => $row->address->id, $page->items);
    $this->list = fn (string $kind, Actor $as, array $filters = []): array => ($this->in)(fn (RecordKinds $kinds) => ($this->ids)($kinds->list($kinds->query($kind, $filters), $as)));
    $this->search = fn (string $kind, string $text, Actor $as): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->search(new TextQuery($text), $kinds->query($kind), $as));
    $this->total = fn (Actor $as, array $filters = []): RecordTotal => ($this->in)(fn (RecordKinds $kinds) => $kinds->total('invoices', 'amount_due', $filters, $as));
    $this->own = ['invoices' => $this->invoice, 'credit_notes' => $this->credit, 'payments' => $this->payment, 'quotes' => $this->quote];
    expect(CompanyActions::run($this->company, new ErasePerson($this->customer), actor: $this->asApp)->ok())->toBeTrue();
});

it('Bára záznamy vymazaného nevypíše ani podle zakázky a zákazníka, aplikace řemeslníka je ukazuje dál', function (string $kind) {
    expect(($this->list)($kind, $this->bara))->toBe($kind === 'invoices' ? [$this->other] : [])
        ->and(($this->list)($kind, $this->bara, ['job_id' => $this->job]))->toBe([])
        ->and(($this->list)($kind, $this->bara, ['person_id' => $this->customer]))->toBe([])
        ->and(($this->list)($kind, $this->asApp, ['job_id' => $this->job]))->toBe([$this->own[$kind]]);
})->with(ERASED_RECORD_KINDS);

it('jménem ze snímku dokladu Bára nic vymazaného nenajde, registr za řemeslníka ano', function (string $kind) {
    expect(($this->ids)(($this->search)($kind, 'Novák', $this->bara)))->not->toContain($this->own[$kind])
        ->and(($this->ids)(($this->search)($kind, 'Novák', $this->asApp)))->toContain($this->own[$kind]);
})->with(['invoices', 'credit_notes', 'payments']);

it('celým číslem dokladu Bára najde fakturu i její platbu, bez jména odběratele; aplikace se jménem', function () {
    $invoices = ($this->search)('invoices', '2026000001', $this->bara);
    $payments = ($this->search)('payments', '2026000001', $this->bara);
    $app = ($this->search)('invoices', '2026000001', $this->asApp);

    expect(($this->ids)($invoices))->toBe([$this->invoice])
        ->and($invoices->items[0]->subtitle)->toBe('15 130 Kč, zbývá 13 480 Kč, splatnost 2026-11-19')
        ->and(($this->ids)($payments))->toBe([$this->payment])
        ->and($payments->items[0]->subtitle)->toBe('faktura 2026000001, ručně zapsaná')
        ->and($app->items[0]->subtitle)->toBe('Jan Novák, 15 130 Kč, zbývá 13 480 Kč, splatnost 2026-11-19')
        ->and(($this->ids)(($this->search)('invoices', '202600000', $this->bara)))->toBe([]);
});

it('číslem dobropisu Bára najde dobropis bez jména odběratele', function () {
    $found = ($this->search)('credit_notes', 'D2026000001', $this->bara);

    expect(($this->ids)($found))->toBe([$this->credit])
        ->and($found->items[0]->subtitle)->toBe('-650 Kč');
});

it('doklad přečtený podle adresy nese pro Báru zakázku a zákazníka, ale ne jméno; aplikace jméno má', function (string $kind) {
    $read = fn (Actor $as): ?array => ($this->in)(fn (RecordKinds $kinds) => $kinds->read("{$kind}/{$this->own[$kind]}", $as));

    expect($read($this->bara))->toMatchArray(['buyer' => null, 'job' => "jobs/{$this->job}", 'customer' => "people/{$this->customer}"])
        ->and($read($this->asApp)['buyer'] ?? null)->toBe('Jan Novák');
})->with(['invoices', 'credit_notes']);

it('důvod opravy dobropisu vymazaného Bára nepřečte, aplikace ano a doklad ho drží dál', function () {
    $reason = fn (Actor $as): ?string => ($this->in)(fn (RecordKinds $kinds) => ($kinds->read("credit_notes/{$this->credit}", $as) ?? [])['correction_reason']);

    expect($reason($this->bara))->toBeNull()
        ->and($reason($this->asApp))->toBe(CreditNotes::REASON)
        ->and(DocumentDrafts::load($this->company, $this->credit)->correction_reason)->toBe(CreditNotes::REASON);
});

it('nabídku vymazaného Bára nepřečte ani podle adresy z dřívějška, aplikace ano', function () {
    $read = fn (Actor $as): array => ($this->in)(fn (RecordKinds $kinds) => [$kinds->read("quotes/{$this->quote}", $as)['address'] ?? null, $kinds->row("quotes/{$this->quote}", $as)?->address->id]);

    expect($read($this->bara))->toBe([null, null])
        ->and($read($this->asApp))->toBe(["quotes/{$this->quote}", $this->quote]);
});

it('součet pro Báru vymazaného nepočítá a řekne to, aplikace ho má celý', function () {
    $bara = ($this->total)($this->bara);
    $app = ($this->total)($this->asApp);

    expect([$bara->value, $bara->count, $bara->notes])->toBe([1513000, 1, [sprintf(OfferedRecords::HIDDEN, 1)]])
        ->and([$app->value, $app->count, $app->notes])->toBe([1513000 + 1348000, 2, []])
        // Součet, do kterého by žádný záznam vymazaného nevstoupil, poznámku nemá.
        ->and(($this->total)($this->bara, ['billing_state' => 'paid'])->notes)->toBe([]);
});

it('výpis a hledání Báře řeknou, kolik záznamů vymazaných v nich chybí, místo že nic takového není', function () {
    $page = fn (string $kind, array $filters, Actor $as): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->list($kinds->query($kind, $filters), $as));
    $byJob = $page('invoices', ['job_id' => $this->job], $this->bara);
    $payments = $page('payments', ['document_id' => $this->invoice], $this->bara);
    $all = $page('invoices', [], $this->bara);
    $others = $page('invoices', ['job_id' => DocumentDrafts::load($this->company, $this->other)->job_id], $this->bara);
    $unknown = ($this->search)('invoices', 'Dvořák', $this->bara);
    $fact = sprintf(OfferedRecords::HIDDEN, 1);

    expect([$byJob->items, $byJob->hidden])->toBe([[], 1])
        ->and([$payments->items, $payments->hidden])->toBe([[], 1])
        ->and([($this->ids)($all), $all->hidden])->toBe([[$this->other], 1])
        ->and([($this->ids)($others), $others->hidden])->toBe([[$this->other], 0])
        ->and($page('invoices', ['job_id' => $this->job], $this->asApp)->hidden)->toBe(0)
        // Hledání počet nese, jen když nic nenašlo, a počítá ho z filtrů, ne ze shody se jménem.
        ->and([$unknown->items, $unknown->hidden])->toBe([[], 1])
        ->and(($this->search)('invoices', '2026000001', $this->bara)->hidden)->toBe(0)
        ->and(($this->search)('invoices', '2026000002', $this->bara)->hidden)->toBe(0)
        ->and(($this->search)('invoices', 'Dvořák', $this->asApp)->hidden)->toBe(0)
        ->and(SourcedResult::page('list_records', $byJob, 'NIC TAKOVÉHO')->text)->toContain($fact)->not->toContain('NIC TAKOVÉHO')
        ->and(SourcedResult::page('list_records', $all, 'NIC TAKOVÉHO')->text)->toContain($fact, $this->other)
        ->and(SourcedResult::page('list_records', $others, 'NIC TAKOVÉHO')->text)->not->toContain('vymazan')
        // Hledání bez nálezu si radu nechá (slovo jinak, přeskočené druhy) a jen k ní přidá, jak na doklady vymazaných.
        ->and(SourcedResult::matches('search_records', $unknown, 'NIC TAKOVÉHO')->text)->toContain('NIC TAKOVÉHO '.OfferedRecords::SEARCHED)->not->toContain('chybí')
        ->and(SourcedResult::matches('search_records', ($this->search)('invoices', 'Dvořák', $this->asApp), 'NIC TAKOVÉHO')->text)->toContain('NIC TAKOVÉHO')->not->toContain('vymazan');
});

it('doklad přímo na vymazaného člověka Bára nevypíše, registr za řemeslníka ano', function () {
    PersonDocuments::move($this->company, $this->invoice, $this->customer);

    expect(($this->list)('invoices', $this->bara))->toBe([$this->other])
        ->and(($this->list)('invoices', $this->bara, ['person_id' => $this->customer]))->toBe([])
        ->and(($this->list)('invoices', $this->asApp, ['person_id' => $this->customer]))->toBe([$this->invoice]);
});

it('jiná firma číslem dokladu vymazaného nic nenajde', function () {
    $other = Companies::create('Malíři');
    $member = Companies::user();
    Companies::addMember($other, $member);
    $found = CompanyContext::run($other->id, fn () => app(RecordKinds::class)->search(new TextQuery('2026000001'), app(RecordKinds::class)->query('invoices'), Actor::assistantFor($other->id, $member->id)));

    expect($found->items)->toBe([])->and($found->count)->toBe(0);
});
